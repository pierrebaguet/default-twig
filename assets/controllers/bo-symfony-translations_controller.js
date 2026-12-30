import { Controller } from '@hotwired/stimulus';

// Same rule as MessageFormatCheck (PHP), which refuses what this one lets through.
const VARIABLE_PATTERN = /%[A-Za-z_][A-Za-z0-9_]*%?|\{[A-Za-z_][A-Za-z0-9_]*\}/g;

/**
 * Drives the editor of a theme translated by the framework translator
 * (configuration/translations/_framework_editor.html.twig).
 *
 * Every message is in the page: the search and the "missing only" filter hide
 * rows in the browser. On submit, the changed rows only are sent, as one JSON
 * object (`changes`, message id => translation, empty removes it), so the size
 * of the catalogue never meets the `max_input_vars` limit of PHP.
 *
 * A translation that drops or adds a variable of the original text, or a plural
 * original translated without its forms, is flagged while typing and blocks the
 * submit; the server refuses it as well.
 *
 * Targets:
 *   - `row` one per message, with `data-id`, `data-reference` and `data-missing`.
 *   - `input` the translation field of a row, with `data-original`.
 *   - `feedback` the error text under each field.
 *   - `search`, `missingOnly` the filters; `shownCount` the number of rows shown.
 *   - `changes` the hidden field the submit fills.
 *   - `messages` a template carrying the translated error texts.
 */
export default class extends Controller {
    static targets = ['row', 'input', 'feedback', 'search', 'missingOnly', 'shownCount', 'changes', 'messages'];

    connect() {
        this.submitting = false;
        this.searchTexts = new WeakMap();
        this.unloadGuard = (event) => {
            if (!this.submitting && this.#changedFields().length > 0) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', this.unloadGuard);
    }

    disconnect() {
        window.removeEventListener('beforeunload', this.unloadGuard);
    }

    filter() {
        const query = this.hasSearchTarget ? this.searchTarget.value.trim().toLowerCase() : '';
        const missingOnly = this.hasMissingOnlyTarget && this.missingOnlyTarget.checked;
        let shown = 0;

        this.rowTargets.forEach((row) => {
            const field = row.querySelector('[data-original]');
            const matches = query === ''
                || this.#searchText(row).includes(query)
                || (field?.value ?? '').toLowerCase().includes(query);
            const visible = matches && (!missingOnly || row.dataset.missing === '1');

            row.hidden = !visible;
            shown += visible ? 1 : 0;
        });

        this.#showCount(shown);
    }

    track(event) {
        this.#validate(event.currentTarget);
    }

    submit(event) {
        const changed = this.#changedFields();
        const invalid = changed.filter((field) => !this.#validate(field));

        if (invalid.length > 0) {
            event.preventDefault();
            this.#reveal(invalid[0]);
            invalid[0].focus();

            return;
        }

        const changes = {};
        changed.forEach((field) => {
            changes[field.closest('tr').dataset.id] = field.value;
        });

        this.changesTarget.value = JSON.stringify(changes);
        this.submitting = true;
    }

    // The search or the "missing only" filter may hide the row that blocks the save.
    #reveal(field) {
        const row = field.closest('tr');

        if (row.hidden) {
            row.hidden = false;
            this.#showCount(this.rowTargets.filter((other) => !other.hidden).length);
        }
    }

    #showCount(shown) {
        if (this.hasShownCountTarget) {
            this.shownCountTarget.textContent = String(shown);
        }
    }

    #changedFields() {
        return this.inputTargets.filter((field) => field.value !== field.dataset.original);
    }

    #validate(field) {
        const row = field.closest('tr');
        const error = field.value === '' ? null : this.#violation(row.dataset.reference ?? row.dataset.id, field.value);
        const feedback = row.querySelector('.invalid-feedback');

        field.classList.toggle('is-invalid', error !== null);
        field.classList.toggle('border-primary', error === null && field.value !== field.dataset.original);
        if (feedback) {
            feedback.textContent = error ?? '';
        }

        return error === null;
    }

    #violation(reference, translation) {
        const expected = this.#variables(reference);

        if (expected.join(' ') !== this.#variables(translation).join(' ')) {
            return this.#message('variables').replace('%variables%', expected.join(' ') || '-');
        }

        if (reference.includes('|') && !translation.includes('|')) {
            return this.#message('plural');
        }

        return null;
    }

    #variables(message) {
        return [...new Set(message.match(VARIABLE_PATTERN) ?? [])].sort();
    }

    #message(name) {
        return this.hasMessagesTarget ? (this.messagesTarget.dataset[name] ?? name) : name;
    }

    #searchText(row) {
        if (!this.searchTexts.has(row)) {
            this.searchTexts.set(row, row.textContent.toLowerCase());
        }

        return this.searchTexts.get(row);
    }
}
