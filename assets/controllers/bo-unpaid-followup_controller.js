import { Controller } from '@hotwired/stimulus';

const HOURS_PER_DAY = 24;
const MAXIMUM_DELAY_HOURS = 8760;

/**
 * The follow-up of unpaid orders: adds and removes reminders, and redraws the timeline as
 * the delays are typed. The server decides what is accepted.
 */
export default class extends Controller {
    static targets = [
        'row',
        'list',
        'prototype',
        'add',
        'remove',
        'timeline',
        'cancelEnabled',
        'cancelDelay',
        'cancelUnit',
    ];

    static values = { texts: Object };

    connect() {
        this.addTarget.hidden = false;
        this.refresh();
    }

    removeTargetConnected(button) {
        button.hidden = false;
    }

    add() {
        const delays = this.rowTargets.map((row) => this.rowHours(row)).filter((hours) => hours !== null);
        const hours = Math.min((delays.length > 0 ? Math.max(...delays) : 0) + HOURS_PER_DAY, MAXIMUM_DELAY_HOURS);
        const index = this.nextIndex();

        this.listTarget.insertAdjacentHTML('beforeend', this.prototypeTarget.innerHTML.replaceAll('__name__', index));

        const row = this.listTarget.lastElementChild;
        const wholeDays = hours % HOURS_PER_DAY === 0;
        const messages = row.querySelector('select');
        messages.value = [...messages.options].find((option) => option.value !== '')?.value ?? '';
        row.querySelector('[name$="[delay]"]').value = wholeDays ? hours / HOURS_PER_DAY : hours;
        row.querySelector('[name$="[unit]"]').value = wholeDays ? 'days' : 'hours';
        this.refresh();
        messages.focus();
    }

    remove(event) {
        const row = event.currentTarget.closest('[data-bo-unpaid-followup-target="row"]');
        const next = row.nextElementSibling ?? row.previousElementSibling;

        row.remove();
        this.refresh();
        (next?.querySelector('select') ?? this.addTarget).focus();
    }

    refresh() {
        this.rowTargets.forEach((row, position) => {
            const number = position + 1;
            const label = this.textsValue.row.replace('%number%', number);
            row.setAttribute('aria-label', label);
            row.querySelector('[data-row-label]').textContent = label;
            row.querySelector('button').setAttribute('aria-label', this.textsValue.remove.replace('%number%', number));
        });
        this.drawTimeline();
    }

    drawTimeline() {
        const steps = this.rowTargets
            .map((row) => ({ kind: 'reminder', hours: this.rowHours(row) }))
            .concat(this.cancelEnabledTarget.checked
                ? [{ kind: 'cancel', hours: this.toHours(this.cancelDelayTarget.value, this.cancelUnitTarget.value) }]
                : [])
            .filter((step) => step.hours !== null)
            .sort((first, second) => first.hours - second.hours);

        const [start] = this.timelineTarget.children;
        const items = steps.map((step) => {
            const wholeDays = step.hours % HOURS_PER_DAY === 0;
            const count = wholeDays ? step.hours / HOURS_PER_DAY : step.hours;
            const unit = wholeDays ? 'day' : 'hour';
            const text = this.textsValue[`${step.kind}_${unit}${count === 1 ? '' : 's'}`].replace('%count%', count);

            const item = start.cloneNode(true);
            item.querySelector('[data-arrow]').classList.remove('d-none');
            item.querySelector('.badge').textContent = text;

            return item;
        });

        this.timelineTarget.replaceChildren(start, ...items);
    }

    rowHours(row) {
        return this.toHours(row.querySelector('[name$="[delay]"]').value, row.querySelector('[name$="[unit]"]').value);
    }

    toHours(delay, unit) {
        if (!/^\+?[1-9]\d*$/.test(delay.trim())) {
            return null;
        }

        const hours = Number(delay) * (unit === 'days' ? HOURS_PER_DAY : 1);

        return hours >= 1 && hours <= MAXIMUM_DELAY_HOURS ? hours : null;
    }

    nextIndex() {
        const indexes = this.rowTargets.map((row) => Number(row.querySelector('select').name.match(/\[reminders\]\[(\d+)\]/)[1]));

        return Math.max(-1, ...indexes) + 1;
    }
}
