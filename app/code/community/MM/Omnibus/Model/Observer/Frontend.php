<?php

/**
 * Adds the omnibus notice next to a crossed-out price.
 *
 * The block markup is read from the transport and modified with the DOM helper.
 * When the store view also shows the amount, the lowest price of the reference
 * period is read from the compliance index: one select for the products of a
 * collection, a single lookup for a product loaded on its own.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

class MM_Omnibus_Model_Observer_Frontend
{
    /**
     * Product data key carrying the lowest price of the reference window. It
     * travels with the product, so the price blocks of the same product read the
     * model instead of querying the index again.
     */
    private const LOWEST_PRICE_KEY = 'omnibus_lowest_price';

    /**
     * Products already decorated in this request. Storefront themes render the same
     * product price more than once (product page, options area, sticky bar): the
     * notice must appear only next to the first one, not three times.
     *
     * Static because the dispatcher instantiates the observer for every event:
     * an instance property would not survive to the next price block.
     *
     * @var array<int, bool>
     */
    private static array $notifiedProducts = [];

    /**
     * Lowest price of a whole listing with one select: the index is not read once
     * per product, and a disabled option costs no query at all.
     */
    #[Maho\Config\Observer('catalog_product_collection_load_after', area: 'frontend')]
    public function addLowestPriceToCollection(Maho\Event\Observer $event): void
    {
        $helper = Mage::helper('mm_omnibus');
        if (!$helper instanceof MM_Omnibus_Helper_Data
            || !$helper->isEnabled()
            || !$helper->shouldShowLowestPrice()
        ) {
            return;
        }

        $collection = $event->getEvent()->getCollection();
        if (!$collection instanceof Mage_Catalog_Model_Resource_Product_Collection) {
            return;
        }

        $productIds = [];
        foreach ($collection->getItems() as $product) {
            if ($product instanceof Mage_Catalog_Model_Product) {
                $productIds[] = (int) $product->getId();
            }
        }

        $prices = $this->index()->getLowestPricesByProductIds($productIds, $this->websiteId());

        foreach ($collection->getItems() as $product) {
            if ($product instanceof Mage_Catalog_Model_Product) {
                $product->setData(self::LOWEST_PRICE_KEY, $prices[(int) $product->getId()] ?? null);
            }
        }
    }

    #[Maho\Config\Observer('core_block_abstract_to_html_after', area: 'frontend')]
    public function appendOmnibusNotice(Maho\Event\Observer $event): void
    {
        $helper = Mage::helper('mm_omnibus');
        if (!$helper instanceof MM_Omnibus_Helper_Data || !$helper->isEnabled()) {
            return;
        }

        $block = $event->getEvent()->getBlock();
        if (!$block instanceof Mage_Catalog_Block_Product_Price) {
            return;
        }

        $transport = $event->getEvent()->getTransport();
        if (!$transport instanceof Maho\DataObject) {
            return;
        }

        $html = (string) $transport->getHtml();
        if (!str_contains($html, 'class="special-price"')) {
            return;
        }

        $productId = $this->resolveProductId($block, $html);
        if ($productId > 0 && isset(self::$notifiedProducts[$productId])) {
            return;
        }

        $htmlHelper = new MM_Omnibus_Helper_Html();

        $showLowestPrice = $helper->shouldShowLowestPrice();
        $crossedOutPrice = $showLowestPrice && $helper->shouldUseCrossedOutPrice();
        $product = $block->getProduct();

        $lowestPrice = null;
        if ($showLowestPrice) {
            $lowestPrice = $crossedOutPrice
                ? $this->referencePrice($product)
                : $this->lowestPrice($product, $productId);
        }
        $variants = $showLowestPrice && !$crossedOutPrice
            ? $this->variantTexts($product, $helper->getReferencePeriod())
            : [];
        $notice = $this->getNoticeHtml($productId, $lowestPrice, $variants, $crossedOutPrice);
        $selector = $helper->getPriceBoxSelector();

        $result = match ($helper->getNoticePosition()) {
            MM_Omnibus_Helper_Data::POSITION_BEFORE => $htmlHelper->insertBefore($html, $selector, $notice),
            MM_Omnibus_Helper_Data::POSITION_AFTER => $htmlHelper->insertAfter($html, $selector, $notice),
            default => $htmlHelper->appendTo($html, $selector, $notice),
        };

        if ($result === $html) {
            return;
        }

        $transport->setHtml($result);

        if ($productId > 0) {
            self::$notifiedProducts[$productId] = true;
        }
    }

    /**
     * Product the price block belongs to: the block carries it, the markup carries
     * it as well (`id="product-price-<id>"`, `id="old-price-<id>"`).
     */
    private function resolveProductId(Mage_Catalog_Block_Product_Price $block, string $html): int
    {
        $product = $block->getProduct();
        if ($product instanceof Mage_Catalog_Model_Product && $product->getId()) {
            return (int) $product->getId();
        }

        if (preg_match('/id="(?:product-price|old-price)-(\d+)"/', $html, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Amount the notice prints: the lowest price of the reference window, or the
     * crossed-out price itself when the history has nothing cheaper, so the notice
     * always carries a figure.
     *
     * A product of a collection already carries the indexed value (see
     * `addLowestPriceToCollection()`); a product loaded on its own costs one
     * lookup, which is then kept on the model for its other price blocks.
     */
    private function lowestPrice(mixed $product, int $productId): ?float
    {
        $product = $product instanceof Mage_Catalog_Model_Product && $product->getId() ? $product : null;

        $lowest = $this->indexedLowestPrice($product, $productId);
        if ($lowest !== null) {
            return $lowest;
        }

        if ($product === null) {
            return null;
        }

        $reference = $this->priceCalculator()->getDisplayedReferencePrice($product);

        return $reference > 0 ? $reference : null;
    }

    private function indexedLowestPrice(?Mage_Catalog_Model_Product $product, int $productId): ?float
    {
        if ($product instanceof Mage_Catalog_Model_Product && $product->hasData(self::LOWEST_PRICE_KEY)) {
            $value = $product->getData(self::LOWEST_PRICE_KEY);

            return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
        }

        if ($productId <= 0) {
            return null;
        }

        $row = $this->index()->getRow($productId, $this->websiteId());
        $value = $row === null ? null : (float) $row['lowest_price'];

        if ($product instanceof Mage_Catalog_Model_Product) {
            $product->setData(self::LOWEST_PRICE_KEY, $value);
        }

        return $value !== null && $value > 0 ? $value : null;
    }

    /**
     * @param array<int, string> $variants notice text per child of a configurable, keyed by child id
     */
    private function getNoticeHtml(
        int $productId,
        ?float $lowestPrice,
        array $variants = [],
        bool $crossedOutPrice = false,
    ): string {
        $helper = Mage::helper('mm_omnibus');
        if (!$helper instanceof MM_Omnibus_Helper_Data) {
            return '';
        }

        $period = $helper->getReferencePeriod();
        $text = $this->buildText($this->formatAmount($lowestPrice), $period);
        $textTemplate = $crossedOutPrice
            ? $helper->__('Lowest price in the last %d days: %s', $period, '{price}')
            : '';

        $block = Mage::app()->getLayout()
            ->createBlock('core/template', 'mm_omnibus.notice.' . $productId)
            ->setTemplate('mm/omnibus/notice.phtml')
            ->setData('period', $period)
            ->setData('text', $text)
            ->setData('variants', $variants)
            ->setData('crossed_out', $crossedOutPrice)
            ->setData('text_template', $textTemplate);

        return (string) $block->toHtml();
    }

    /**
     * Crossed-out price of the product as the price block prints it, used when
     * the merchant chooses to read the notice amount from the page instead of
     * the index.
     */
    private function referencePrice(mixed $product): ?float
    {
        if (!$product instanceof Mage_Catalog_Model_Product || !$product->getId()) {
            return null;
        }

        $reference = $this->priceCalculator()->getDisplayedReferencePrice($product);

        return $reference > 0 ? $reference : null;
    }

    /**
     * Notice text of every child of a configurable, keyed by child product id.
     *
     * On a configurable the amount belongs to the variant the shopper picks, so
     * the storefront script swaps the text when the options select a child. Each
     * text is built here, with the same amount rule as the product's own notice:
     * the indexed lowest price when the window has one, the child's crossed-out
     * price otherwise.
     *
     * @return array<int, string>
     */
    private function variantTexts(?Mage_Catalog_Model_Product $product, int $period): array
    {
        if (!$product instanceof Mage_Catalog_Model_Product
            || !$product->getId()
            || $product->getTypeId() !== Mage_Catalog_Model_Product_Type::TYPE_CONFIGURABLE
        ) {
            return [];
        }

        $typeInstance = $product->getTypeInstance(true);
        if (!$typeInstance instanceof Mage_Catalog_Model_Product_Type_Configurable) {
            return [];
        }

        $childIds = $typeInstance->getUsedProductIds($product);
        if ($childIds === []) {
            return [];
        }

        $prices = $this->index()->getLowestPricesByProductIds($childIds, $this->websiteId());

        // The child's own price is only needed when the window has no indexed
        // lowest price: the notice then falls back to its current crossed-out
        // price, like the product's own notice does.
        $missing = [];
        foreach ($childIds as $childId) {
            if (!isset($prices[$childId]) || $prices[$childId] <= 0) {
                $missing[] = $childId;
            }
        }
        $children = $missing === [] ? [] : $this->loadChildren($missing);

        $calculator = $this->priceCalculator();

        $texts = [];
        foreach ($childIds as $childId) {
            $amount = $prices[$childId] ?? null;
            if ($amount === null || $amount <= 0) {
                $child = $children[$childId] ?? null;
                $amount = $child instanceof Mage_Catalog_Model_Product
                    ? $calculator->getDisplayedReferencePrice($child)
                    : null;
            }
            $texts[$childId] = $this->buildText($this->formatAmount($amount), $period);
        }

        return $texts;
    }

    /**
     * Child products with the attributes the reference price needs. The
     * used-product collection of the configurable type selects no price
     * attribute, so the children are read here with price and tax class.
     *
     * @param int[] $childIds
     *
     * @return array<int, Mage_Catalog_Model_Product>
     */
    private function loadChildren(array $childIds): array
    {
        $collection = Mage::getResourceModel('catalog/product_collection')
            ->addAttributeToSelect(['price', 'tax_class_id'])
            ->addFieldToFilter('entity_id', ['in' => $childIds]);

        $store = Mage::app()->getStore();
        if ($store instanceof Mage_Core_Model_Store && $store->getId()) {
            $collection->addStoreFilter($store);
        }

        $children = [];
        foreach ($collection as $child) {
            if ($child instanceof Mage_Catalog_Model_Product) {
                $children[(int) $child->getId()] = $child;
            }
        }

        return $children;
    }

    private function buildText(?string $amount, int $period): string
    {
        $helper = Mage::helper('mm_omnibus');
        if (!$helper instanceof MM_Omnibus_Helper_Data) {
            return '';
        }

        return $amount === null
            ? $helper->__('Lowest price in the last %d days.', $period)
            : $helper->__('Lowest price in the last %d days: %s', $period, $amount);
    }

    /**
     * Amount in the currency of the store view, as plain text: the notice keeps
     * its own style on every theme instead of inheriting the price markup.
     */
    private function formatAmount(?float $amount): ?string
    {
        if ($amount === null || $amount <= 0) {
            return null;
        }

        $store = Mage::app()->getStore();
        if (!$store instanceof Mage_Core_Model_Store) {
            return null;
        }

        $formatted = $store->formatPrice($amount, false);

        return is_scalar($formatted) ? (string) $formatted : null;
    }

    private function index(): MM_Omnibus_Model_Resource_Compliance_Index
    {
        $resource = Mage::getResourceSingleton('mm_omnibus/compliance_index');

        if (!$resource instanceof MM_Omnibus_Model_Resource_Compliance_Index) {
            throw new \RuntimeException('The omnibus compliance index resource is not available.');
        }

        return $resource;
    }

    private function priceCalculator(): MM_Omnibus_Model_Service_PriceCalculator
    {
        return new MM_Omnibus_Model_Service_PriceCalculator();
    }

    /**
     * Website of the store view being rendered, null when there is none (admin
     * context): a zero website id must not filter the index, it would hide every row.
     */
    private function websiteId(): ?int
    {
        $store = Mage::app()->getStore();
        if (!$store instanceof Mage_Core_Model_Store) {
            return null;
        }

        $websiteId = (int) $store->getWebsiteId();

        return $websiteId > 0 ? $websiteId : null;
    }
}
