import { Controller } from '@hotwired/stimulus';

/**
 * The "To order" form. A supplier card holds the lines the core proposed to order from it; the
 * supplier of a line can be changed in place. The line then takes the price, the minimum, the
 * pack, the reference and the lead time of the supplier chosen (carried by the line, no request; the default lead time of the
 * shop, shown as an estimate linking to the supplier, when the supplier has none), and its amount leaves the total
 * and the free shipping left of the first supplier for those of the chosen one. The server
 * computes the orders again on submit: these figures are only a preview.
 *
 * Usage:
 *   <form data-controller="bo-replenishment" data-bo-replenishment-locale-value="en-US">
 *       <div data-replenishment-group data-supplier-id="3" data-free-shipping="150" data-currency="EUR">
 *           <input type="checkbox" data-replenishment-all data-action="change->bo-replenishment#toggleAll">
 *           <strong data-replenishment-total></strong>
 *           <span data-replenishment-remaining data-left-template="%amount% left" data-reached-text="reached"></span>
 *           <tr data-bo-replenishment-target="line" data-needed="5" data-decimals="0" data-terms='{"3": {"price": 4.5, "minimum": null, "pack": 6}}'>
 *               <input type="checkbox" data-replenishment-check data-action="change->bo-replenishment#refresh">
 *               <input type="number" data-replenishment-quantity data-action="input->bo-replenishment#refresh">
 *               <select data-replenishment-supplier data-action="change->bo-replenishment#changeSupplier">...</select>
 *               <td data-replenishment-terms data-minimum-template="min. %quantity%" data-pack-template="by %quantity%"></td>
 *               <td data-replenishment-unit-price></td>
 *               <span data-replenishment-supplier-ref data-label="Supplier ref."></span>
 *               <td data-replenishment-lead-time data-count-template="%count% day(s)" data-unknown-text="unknown lead time"
 *                   data-estimated-template="%count% day(s) (estimated)" data-estimated-title="Enter the lead time on the supplier sheet"></td>
 *           </tr>
 *       </div>
 *   </form>
 */
export default class extends Controller {
    static targets = ['line'];

    static values = {
        locale: { type: String, default: 'en-US' },
    };

    connect() {
        this.refresh();
    }

    toggleAll(event) {
        const group = event.currentTarget.closest('[data-replenishment-group]');
        group.querySelectorAll('[data-replenishment-check]').forEach((check) => { check.checked = event.currentTarget.checked; });
        this.refresh();
    }

    changeSupplier(event) {
        const line = event.currentTarget.closest('[data-bo-replenishment-target="line"]');
        const terms = this.termsOf(line);

        if (terms) {
            const quantity = line.querySelector('[data-replenishment-quantity]');
            const needed = parseFloat(line.dataset.needed);

            if (quantity && needed > 0) {
                quantity.value = this.orderedQuantity(needed, terms, parseInt(line.dataset.decimals || '0', 10));
            }

            this.showTerms(line, terms);
        }

        this.refresh();
    }

    refresh() {
        const totals = {};

        this.lineTargets.forEach((line) => {
            const check = line.querySelector('[data-replenishment-check]');

            if (!check || !check.checked) {
                return;
            }

            const terms = this.termsOf(line);
            const quantity = line.querySelector('[data-replenishment-quantity]');

            if (terms && null !== terms.price && quantity) {
                const supplier = this.supplierOf(line);
                totals[supplier] = (totals[supplier] || 0) + (parseFloat(quantity.value) || 0) * terms.price;
            }
        });

        this.element.querySelectorAll('[data-replenishment-group]').forEach((group) => {
            const checks = group.querySelectorAll('[data-replenishment-check]');
            const checked = Array.from(checks).filter((check) => check.checked).length;
            const all = group.querySelector('[data-replenishment-all]');

            if (all) {
                all.checked = checked > 0 && checked === checks.length;
                all.indeterminate = checked > 0 && checked < checks.length;
            }

            const total = totals[group.dataset.supplierId] || 0;
            const currency = group.dataset.currency || '';
            const totalElement = group.querySelector('[data-replenishment-total]');
            const remainingElement = group.querySelector('[data-replenishment-remaining]');

            if (totalElement) {
                totalElement.textContent = this.money(total, currency);
            }

            if (remainingElement && '' !== (group.dataset.freeShipping || '')) {
                const left = Math.max(0, parseFloat(group.dataset.freeShipping) - total);
                remainingElement.textContent = left > 0
                    ? (remainingElement.dataset.leftTemplate || '%amount% left').replace('%amount%', this.money(left, currency))
                    : (remainingElement.dataset.reachedText || 'reached');
            }
        });
    }

    supplierOf(line) {
        const supplier = line.querySelector('[data-replenishment-supplier]');

        return supplier ? String(supplier.value) : String(line.closest('[data-replenishment-group]').dataset.supplierId);
    }

    termsOf(line) {
        if (!line.dataset.terms) {
            return null;
        }

        return JSON.parse(line.dataset.terms)[this.supplierOf(line)] || null;
    }

    /** What the core does: at least the minimum, a whole number of packs, else the decimals of the stock. */
    orderedQuantity(needed, terms, decimals) {
        let quantity = needed;

        if (terms.minimum && quantity < terms.minimum) {
            quantity = terms.minimum;
        }

        if (terms.pack && terms.pack > 0) {
            quantity = Math.ceil(this.round6(quantity / terms.pack)) * terms.pack;
        } else {
            const scale = 10 ** decimals;
            quantity = Math.ceil(this.round6(quantity * scale)) / scale;
        }

        return String(Number(quantity.toFixed(Math.max(decimals, 6))));
    }

    round6(value) {
        return Math.round(value * 1e6) / 1e6;
    }

    showTerms(line, terms) {
        const hint = line.querySelector('[data-replenishment-terms]');
        const price = line.querySelector('[data-replenishment-unit-price]');
        const supplierRef = line.querySelector('[data-replenishment-supplier-ref]');
        const leadTime = line.querySelector('[data-replenishment-lead-time]');
        const currency = this.currencyOf(line);

        if (hint) {
            const parts = [];

            if (terms.minimum) {
                parts.push((hint.dataset.minimumTemplate || 'min. %quantity%').replace('%quantity%', terms.minimum));
            }

            if (terms.pack) {
                parts.push((hint.dataset.packTemplate || 'by %quantity%').replace('%quantity%', terms.pack));
            }

            hint.textContent = parts.join(' ');
        }

        if (supplierRef) {
            supplierRef.textContent = terms.supplierRef ? ` · ${supplierRef.dataset.label || 'Supplier ref.'} ${terms.supplierRef}` : '';
        }

        if (leadTime) {
            if (null === terms.leadDays || undefined === terms.leadDays) {
                const unknown = document.createElement('span');
                unknown.className = 'text-body-secondary';
                unknown.textContent = leadTime.dataset.unknownText || 'unknown lead time';
                leadTime.replaceChildren(unknown);
            } else if (terms.leadEstimated) {
                const estimate = document.createElement(terms.supplierUrl ? 'a' : 'span');
                estimate.className = 'text-body-secondary';
                estimate.textContent = (leadTime.dataset.estimatedTemplate || '%count% day(s) (estimated)').replace('%count%', terms.leadDays);
                estimate.dataset.testid = 'replenishment-line-lead-time-estimated';

                if (terms.supplierUrl) {
                    estimate.href = terms.supplierUrl;
                    estimate.title = leadTime.dataset.estimatedTitle || '';
                }

                leadTime.replaceChildren(estimate);
            } else {
                leadTime.textContent = (leadTime.dataset.countTemplate || '%count% day(s)').replace('%count%', terms.leadDays);
            }
        }

        if (price) {
            price.textContent = null === terms.price ? '-' : this.money(terms.price, currency, 6);
        }
    }

    currencyOf(line) {
        const supplier = this.supplierOf(line);
        const group = this.element.querySelector(`[data-replenishment-group][data-supplier-id="${supplier}"]`);

        return group ? (group.dataset.currency || '') : '';
    }

    /** `maximumDecimals`: more decimals than the currency has, for a price agreed below the cent. */
    money(amount, currency, maximumDecimals = null) {
        const precision = null === maximumDecimals ? {} : { maximumFractionDigits: maximumDecimals };

        if ('' === currency) {
            return null === maximumDecimals ? amount.toFixed(2) : new Intl.NumberFormat(this.localeValue, { minimumFractionDigits: 2, ...precision }).format(amount);
        }

        return new Intl.NumberFormat(this.localeValue, { style: 'currency', currency, ...precision }).format(amount);
    }
}
