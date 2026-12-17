// SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
// SPDX-License-Identifier: OSL-3.0

/**
 * Omnibus price notice on product pages.
 *
 * Two modes, both driven by data attributes the server puts on the notice:
 *
 * - `data-omnibus-variants` (default): the text of every child of a configurable,
 *   keyed by child product id, built from the compliance index. The selection is
 *   followed through `configureSubscribe`, the same hook the configurable scripts
 *   use, so a native select change and a swatch click are both covered.
 * - `data-omnibus-crossed-out-price`: the amount is read from the crossed-out
 *   price shown on the page and follows it on every price reload, instead of the
 *   indexed lowest price. Enabled by the merchant in the configuration.
 */
(() => {
    const VARIANTS_ATTRIBUTE = 'data-omnibus-variants';
    const DEFAULT_TEXT_ATTRIBUTE = 'data-omnibus-default-text';
    const CROSSED_OUT_ATTRIBUTE = 'data-omnibus-crossed-out-price';
    const TEMPLATE_ATTRIBUTE = 'data-omnibus-text-template';
    const NOTICE_SELECTOR = `.omnibus-price-notice[${VARIANTS_ATTRIBUTE}], .omnibus-price-notice[${CROSSED_OUT_ATTRIBUTE}]`;

    const parseVariants = (notice) => {
        if (notice.omnibusVariants !== undefined) {
            return notice.omnibusVariants;
        }

        let variants = null;
        try {
            const parsed = JSON.parse(notice.getAttribute(VARIANTS_ATTRIBUTE) || '');
            variants = parsed && typeof parsed === 'object' ? parsed : null;
        } catch {
            variants = null;
        }

        notice.omnibusVariants = variants;

        return variants;
    };

    const selectedChildId = () => {
        const config = window.spConfig;
        if (!config || !config.config || !config.config.attributes) {
            return null;
        }

        const selects = document.querySelectorAll('select.super-attribute-select');
        if (selects.length === 0) {
            return null;
        }

        let candidates = null;
        for (const select of selects) {
            const attributeId = select.attributeId ?? (select.name.match(/super_attribute\[(\d+)\]/) ?? [])[1];
            if (attributeId === undefined || attributeId === null) {
                continue;
            }

            const attribute = config.config.attributes[attributeId];
            if (!attribute || !Array.isArray(attribute.options)) {
                continue;
            }

            const value = select.value;
            const option = attribute.options.find((item) => String(item.id) === String(value));
            if (!value || !option || !Array.isArray(option.products)) {
                return null;
            }

            const products = option.products.map(Number);
            candidates = candidates === null
                ? products
                : candidates.filter((id) => products.includes(id));

            if (candidates.length === 0) {
                return null;
            }
        }

        return candidates !== null && candidates.length > 0 ? candidates[0] : null;
    };

    const crossedOutPriceText = (notice) => {
        const scope = notice.parentElement ?? document;
        const price = scope.querySelector('.old-price .price');
        if (price) {
            return price.textContent.trim();
        }

        const fallback = document.querySelector('.old-price .price');

        return fallback ? fallback.textContent.trim() : null;
    };

    const applyCrossedOutPrice = (notice, text) => {
        const template = notice.getAttribute(TEMPLATE_ATTRIBUTE);
        if (!template) {
            return;
        }

        const amount = crossedOutPriceText(notice);
        if (amount === null || amount === '') {
            return;
        }

        text.textContent = template.replace('{price}', () => amount);
    };

    const refresh = () => {
        const notices = document.querySelectorAll(NOTICE_SELECTOR);
        if (notices.length === 0) {
            return;
        }

        const childId = selectedChildId();
        for (const notice of notices) {
            const text = notice.querySelector('.omnibus-price-notice__text');
            if (!text) {
                continue;
            }

            if (notice.hasAttribute(CROSSED_OUT_ATTRIBUTE)) {
                applyCrossedOutPrice(notice, text);
                continue;
            }

            const variants = parseVariants(notice);
            if (!variants) {
                continue;
            }

            const childText = childId !== null ? variants[String(childId)] : undefined;
            text.textContent = typeof childText === 'string'
                ? childText
                : (notice.getAttribute(DEFAULT_TEXT_ATTRIBUTE) ?? '');
        }
    };

    const subscribe = () => {
        const config = window.spConfig;
        if (config && typeof config.configureSubscribe === 'function') {
            config.configureSubscribe(refresh);
        }
        refresh();
    };

    // Every price reload of the product page (configurable options and custom
    // options alike) goes through `optionsPrice.reload()`, which rewrites the
    // crossed-out price element; read it again once the reload is done.
    const hookOptionsPrice = () => {
        const optionsPrice = window.optionsPrice;
        if (!optionsPrice || typeof optionsPrice.reload !== 'function' || optionsPrice.omnibusReloadHooked) {
            return;
        }

        const reload = optionsPrice.reload.bind(optionsPrice);
        optionsPrice.reload = () => {
            reload();
            refresh();
        };
        optionsPrice.omnibusReloadHooked = true;
    };

    document.addEventListener('DOMContentLoaded', () => {
        subscribe();
        hookOptionsPrice();
        // Product.Config and the swatch script apply the default values on the same
        // event, so one turn later the selection is the final one.
        setTimeout(refresh, 0);
    });
    window.addEventListener('load', refresh);

    subscribe();
    hookOptionsPrice();
})();
