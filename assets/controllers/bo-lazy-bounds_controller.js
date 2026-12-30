import { Controller } from '@hotwired/stimulus';

// Reads the bounds of the range sliders of a filter panel the first time it opens: they walk
// every order of the shop, and the panel stays closed most of the time. Until they arrive, and
// if they never do, the min and max fields next to each slider keep working on their own.
//
//   <div data-controller="bo-lazy-bounds" data-bo-lazy-bounds-url-value="/admin/orders/filter-bounds">
//     <button data-bs-toggle="collapse" data-bs-target="#panel">…</button>
//     <div id="panel" class="collapse">
//       <div data-controller="bo-range-slider" data-bo-range-slider-pending-value="true"
//            data-bo-lazy-bounds-target="slider" data-bounds="amount">…</div>
//     </div>
//   </div>
//
// The URL answers a JSON object of { min, max, step } keyed by the data-bounds of each slider.
export default class extends Controller {
    static targets = ['slider'];

    static values = { url: String };

    connect() {
        this.loaded = false;
        this.boundOnShow = this.load.bind(this);
        this.element.addEventListener('show.bs.collapse', this.boundOnShow);
    }

    disconnect() {
        this.element.removeEventListener('show.bs.collapse', this.boundOnShow);
    }

    async load() {
        if (this.loaded || !this.urlValue) {
            return;
        }

        this.loaded = true;
        this.markBusy(true);

        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const bounds = await response.json();
            this.sliderTargets.forEach((slider) => {
                const own = bounds[slider.dataset.bounds];
                if (own) {
                    slider.dispatchEvent(new CustomEvent('bo-range-slider:bounds', { detail: own }));
                }
            });
        } catch (error) {
            // The fields work without the sliders, and the next opening tries again.
            console.warn('The bounds of the filters could not be read.', error);
            this.loaded = false;
        } finally {
            this.markBusy(false);
        }
    }

    markBusy(busy) {
        this.sliderTargets.forEach((slider) => slider.setAttribute('aria-busy', String(busy)));
    }
}
