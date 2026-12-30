import { Controller } from '@hotwired/stimulus';

/**
 * Sheet of a supplier order.
 *
 * - Adding an article: one search field (reference, name, EAN). Enter never submits a form,
 *   because a barcode scanner sends it after the code: a code of digits adds the article of that
 *   exact EAN, otherwise the first result is added. The field keeps the focus.
 * - Lines: totals, the left amount for free shipping and the minimum order alert are computed
 *   on every keystroke; a changed quantity or price is saved in the background and the field
 *   takes back what the server kept (a quantity rounded up to the pack).
 * - Reception: a scanned EAN adds one to the received quantity of its line. The first scan
 *   empties the quantities prefilled with what is still expected, so that only what was scanned
 *   is received.
 */
export default class extends Controller {
    static targets = ['search', 'quantity', 'results', 'status', 'region', 'scan', 'scanStatus'];

    static values = {
        searchUrl: String,
        addUrl: String,
        sheetUrl: String,
        token: String,
        currency: String,
        locale: String,
        reload: Boolean,
        eanMap: Object,
        unknownEan: String,
        surplus: String,
        noResult: String,
        error: String,
    };

    #timer = null;

    disconnect() {
        clearTimeout(this.#timer);
    }

    // --- search and add ---------------------------------------------------------------------

    search() {
        clearTimeout(this.#timer);
        const term = this.searchTarget.value.trim();
        if (term === '') {
            this.#hideResults();

            return;
        }

        this.#timer = setTimeout(() => this.#fetchResults(term), 200);
    }

    searchKey(event) {
        if (event.key === 'Escape') {
            this.#hideResults();

            return;
        }
        if (event.key !== 'Enter') {
            return;
        }

        // Never submit: a scanner ends its code with Enter.
        event.preventDefault();
        const term = this.searchTarget.value.trim();
        if (term === '') {
            return;
        }

        clearTimeout(this.#timer);
        if (/^\d{8,14}$/.test(term)) {
            this.#add({ ean: term });

            return;
        }

        this.#fetchResults(term).then((results) => {
            if (results.length > 0) {
                this.#add({ product_sale_elements_id: results[0].id });
            }
        });
    }

    pick(event) {
        event.preventDefault();
        this.#add({ product_sale_elements_id: event.currentTarget.dataset.id });
    }

    async #fetchResults(term) {
        let data;
        try {
            const response = await fetch(`${this.searchUrlValue}?q=${encodeURIComponent(term)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            data = response.ok ? await response.json() : null;
        } catch {
            data = null;
        }

        // A failed search is not an empty one: say so instead of "no article found".
        if (data === null) {
            this.#renderResults([], this.errorValue, true);

            return [];
        }

        this.#renderResults(data.results);

        return data.results;
    }

    #renderResults(results, emptyMessage = this.noResultValue, isError = false) {
        this.resultsTarget.replaceChildren();
        if (results.length === 0) {
            const empty = document.createElement('div');
            empty.className = `list-group-item ${isError ? 'text-danger' : 'text-muted'}`;
            empty.textContent = emptyMessage;
            this.resultsTarget.append(empty);
        }

        results.forEach((result) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'list-group-item list-group-item-action';
            item.dataset.id = result.id;
            item.dataset.testid = 'supplier-order-result';
            item.dataset.action = 'click->bo-supplier-order#pick';
            item.textContent = `${result.ref} - ${result.title}${result.ean ? ` (${result.ean})` : ''}${result.in_order ? ' *' : ''}`;
            this.resultsTarget.append(item);
        });
        this.resultsTarget.classList.remove('d-none');
    }

    #hideResults() {
        this.resultsTarget.classList.add('d-none');
        this.resultsTarget.replaceChildren();
    }

    async #add(fields) {
        const body = new FormData();
        body.append('_token', this.tokenValue);
        Object.entries(fields).forEach(([key, value]) => body.append(key, value));
        if (this.hasQuantityTarget && this.quantityTarget.value.trim() !== '') {
            body.append('quantity', this.quantityTarget.value.trim());
        }

        let response;
        try {
            response = await fetch(this.addUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body,
            });
        } catch {
            // Nothing reached the server: the field keeps what was typed.
            this.#say(this.errorValue, true);

            return;
        }
        const data = await response.json().catch(() => ({}));

        this.searchTarget.value = '';
        if (this.hasQuantityTarget) {
            this.quantityTarget.value = '';
        }
        this.#hideResults();

        if (!response.ok || !data.ok) {
            this.#say(data.error ?? this.errorValue, true);
            this.searchTarget.focus();

            return;
        }

        this.#say(data.title ?? '', false);
        if (this.reloadValue) {
            // Not a reload: after a refusal the page is the answer to a POST, which would be sent again.
            window.location.assign(this.sheetUrlValue);

            return;
        }

        await this.#refreshRegion();
        this.searchTarget.focus();
    }

    async #refreshRegion() {
        try {
            // Not the address of the page: after a refusal it is the one the form was posted to.
            const response = await fetch(this.sheetUrlValue, { credentials: 'same-origin' });
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = html.querySelector('[data-bo-supplier-order-target="region"]');
            if (!response.ok || !fresh) {
                throw new Error(`HTTP ${response.status}`);
            }
            this.regionTarget.replaceWith(fresh);
        } catch {
            this.#say(this.errorValue, true);
        }
    }

    #say(message, isError) {
        if (!this.hasStatusTarget) {
            return;
        }
        this.statusTarget.textContent = message;
        this.statusTarget.classList.toggle('text-danger', isError);
    }

    // --- lines ------------------------------------------------------------------------------

    recompute() {
        const money = new Intl.NumberFormat(this.localeValue, { style: 'currency', currency: this.currencyValue });
        const region = this.regionTarget;
        let total = 0;

        region.querySelectorAll('[data-so-line]').forEach((row) => {
            const quantity = parseFloat((row.querySelector('[data-so-qty]')?.value ?? '').replace(',', '.')) || 0;
            // The price is a field for who may change it, a fixed text for who may only see it.
            const priceField = row.querySelector('[data-so-price]');
            const priceText = priceField ? priceField.value : (row.querySelector('[data-so-fixed-price]')?.dataset.soFixedPrice ?? '');
            const price = parseFloat(priceText.replace(',', '.')) || 0;
            total += quantity * price;
            const cell = row.querySelector('[data-so-line-total]');
            if (cell) {
                cell.textContent = money.format(quantity * price);
            }
        });

        const totalCell = region.querySelector('[data-so-total]');
        if (totalCell) {
            totalCell.textContent = money.format(total);
        }

        const free = region.dataset.soFree;
        const franco = region.querySelector('[data-so-franco]');
        if (franco && free !== '') {
            franco.textContent = money.format(Math.max(0, parseFloat(free) - total));
        }

        const minimum = region.dataset.soMinimum;
        const alert = region.querySelector('[data-so-minimum-alert]');
        if (alert && minimum !== '') {
            alert.classList.toggle('d-none', total >= parseFloat(minimum));
        }
    }

    async saveLine(event) {
        // currentTarget is reset once the handler awaits: keep the field.
        const field = event.currentTarget;
        const form = document.getElementById(field.getAttribute('form'));
        if (!form) {
            return;
        }

        let response;
        try {
            response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form),
            });
        } catch {
            // The line was not saved: the page must not look as if it was.
            this.#say(this.errorValue, true);

            return;
        }
        const data = await response.json().catch(() => ({}));
        const row = field.closest('[data-so-line]');

        if (response.ok && data.ok) {
            row.querySelector('[data-so-qty]').value = data.quantity;
            const priceField = row.querySelector('[data-so-price]');
            if (priceField && data.unit_price !== undefined) {
                priceField.value = data.unit_price;
            }
            this.#say(data.notice ?? '', false);
        } else {
            this.#say(data.error ?? this.errorValue, true);
        }

        this.recompute();
    }

    // --- reception --------------------------------------------------------------------------

    checkSurplus(event) {
        const input = event.currentTarget;
        const warning = input.parentElement.querySelector('[data-so-surplus]');
        if (!warning) {
            return;
        }

        const over = parseFloat(input.value || '0') > parseFloat(input.dataset.expected) + 0.000001;
        warning.textContent = over ? this.surplusValue : '';
        warning.classList.toggle('d-none', !over);
    }

    scanKey(event) {
        if (event.key !== 'Enter') {
            return;
        }

        // Never submit: a scanner ends its code with Enter.
        event.preventDefault();
        const code = this.scanTarget.value.trim();
        this.scanTarget.value = '';
        if (code === '') {
            return;
        }

        const lineId = this.eanMapValue[code];
        const input = lineId === undefined ? null : this.element.querySelector(`[data-so-received][data-line-id="${lineId}"]`);
        if (!input) {
            this.scanStatusTarget.textContent = `${this.unknownEanValue} (${code})`;
            this.scanStatusTarget.classList.add('text-danger');

            return;
        }

        if (!this.scanning) {
            this.scanning = true;
            this.element.querySelectorAll('[data-so-received]').forEach((field) => {
                field.value = '';
            });
        }

        input.value = (parseFloat(input.value || '0') || 0) + 1;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        this.scanStatusTarget.textContent = `${code}: ${input.value}`;
        this.scanStatusTarget.classList.remove('text-danger');
        this.scanTarget.focus();
    }
}
