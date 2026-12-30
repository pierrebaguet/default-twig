import { Controller } from '@hotwired/stimulus';

const MINIMUM_SEARCH_LENGTH = 3;
const SEARCH_DELAY = 250;

/**
 * Filter a multi-select with a search box: options whose label does not match
 * the input are hidden client-side. Selected options stay visible to avoid
 * losing the current state when the operator switches.
 *
 * With a `url` value the select only lists part of the records: from three
 * characters on, the server is asked for all the matching ones, listed after the
 * selected options. A shorter term brings the initial list back.
 */
export default class extends Controller {
    static targets = ['input', 'select'];

    static values = { url: String };

    connect() {
        this.listed = this.hasSelectTarget ? Array.from(this.selectTarget.options) : [];
    }

    disconnect() {
        this.cancelSearch();
    }

    filter() {
        if (!this.hasSelectTarget) {
            return;
        }

        const term = (this.inputTarget.value || '').trim();
        this.cancelSearch();

        if (this.hasUrlValue && term.length >= MINIMUM_SEARCH_LENGTH) {
            this.timer = window.setTimeout(() => this.search(term), SEARCH_DELAY);

            return;
        }

        this.restoreList();
        this.hideNotMatching(term.toLocaleLowerCase());
    }

    async search(term) {
        this.request = new AbortController();
        const url = new URL(this.urlValue, window.location.origin);
        url.searchParams.set('q', term);

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: this.request.signal });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            this.showFound(await response.json());
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.restoreList();
                this.hideNotMatching(term.toLocaleLowerCase());
            }
        }
    }

    showFound(found) {
        const selected = Array.from(this.selectTarget.selectedOptions);
        const selectedIds = new Set(selected.map((option) => option.value));
        const others = found
            .filter((choice) => !selectedIds.has(String(choice.id)))
            .map((choice) => new Option(choice.label, choice.id));

        this.replaceOptions([...selected, ...others]);
    }

    /* A customer picked among the search results stays in the list, and selected. */
    restoreList() {
        const listedIds = new Set(this.listed.map((option) => option.value));
        const picked = Array.from(this.selectTarget.selectedOptions);
        const pickedIds = new Set(picked.map((option) => option.value));

        this.listed.forEach((option) => {
            option.selected = pickedIds.has(option.value);
        });
        this.replaceOptions([...picked.filter((option) => !listedIds.has(option.value)), ...this.listed]);
    }

    replaceOptions(options) {
        const selected = options.filter((option) => option.selected);
        options.forEach((option) => {
            option.hidden = false;
        });
        this.selectTarget.replaceChildren(...options);
        selected.forEach((option) => {
            option.selected = true;
        });
    }

    hideNotMatching(term) {
        Array.from(this.selectTarget.options).forEach((option) => {
            const text = (option.text || '').toLocaleLowerCase();
            const matches = term === '' || text.includes(term);
            option.hidden = !matches && !option.selected;
        });
    }

    cancelSearch() {
        window.clearTimeout(this.timer);
        this.request?.abort();
    }
}
