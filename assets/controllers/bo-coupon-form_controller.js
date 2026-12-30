import { Controller } from '@hotwired/stimulus';
import { backOfficeToken, tokenBody } from '../lib/post-request.js';

/**
 * Drives the coupon edit form interactions:
 *  - Trigger mode radios → show or hide the code field, which is only required
 *    for a coupon with a code (an automatic promotion has none).
 *  - Coupon type select → AJAX fetch the inputs partial.
 *  - Free shipping checkbox → toggle the postage card.
 *  - Unlimited checkbox → toggle the max-usage card.
 *  - Conditions: select → AJAX fetch inputs, save POST, edit/delete buttons.
 */
export default class extends Controller {
    static targets = [
        'triggerModeRadio',
        'codeWrap',
        'codeInput',
        'automaticHelp',
        'typeSelect',
        'typeTooltip',
        'inputsContainer',
        'unlimitedCheck',
        'postageCheck',
        'maxUsageWrap',
        'postageWrap',
        'conditionsList',
        'conditionTypeSelect',
        'conditionTooltip',
        'conditionInputs',
        'conditionSaveBtn',
        'conditionAlert',
    ];

    static values = {
        drawInputsUrl: String,
        couponId: Number,
        saveConditionUrl: String,
        summariesUrl: String,
        readInputsUrl: String,
        updateInputsUrl: String,
        deleteConditionUrl: String,
        deleteConfirm: String,
        everyoneConfirm: String,
        failureMessage: String,
        // Thelia\Model\Coupon::TRIGGER_MODE_AUTOMATIC, handed over by the
        // template: the value lives in PHP and is not spelled out twice.
        automaticMode: String,
    };

    static everyoneServiceId = 'thelia.condition.match_for_everyone';

    connect() {
        this.attachConditionListeners();
        this.onTriggerModeChange();
    }

    onTriggerModeChange() {
        if (!this.hasTriggerModeRadioTarget) {
            return;
        }

        const selected = this.triggerModeRadioTargets.find((radio) => radio.checked);
        const isAutomatic = this.hasAutomaticModeValue && selected?.value === this.automaticModeValue;

        if (this.hasCodeWrapTarget) {
            this.codeWrapTarget.hidden = isAutomatic;
        }
        if (this.hasCodeInputTarget) {
            // Dropped, not just hidden: a hidden required field blocks submission.
            this.codeInputTarget.required = !isAutomatic;
        }
        if (this.hasAutomaticHelpTarget) {
            this.automaticHelpTarget.hidden = !isAutomatic;
        }
    }

    typeSelectTargetConnected() {
        this.typeSelectTarget.addEventListener('change', () => this.onTypeChange());
    }

    unlimitedCheckTargetConnected() {
        this.unlimitedCheckTarget.addEventListener('change', () => this.onUnlimitedChange());
    }

    postageCheckTargetConnected() {
        this.postageCheckTarget.addEventListener('change', () => this.onPostageChange());
    }

    conditionTypeSelectTargetConnected() {
        this.conditionTypeSelectTarget.addEventListener('change', () => this.onConditionTypeChange());
    }

    onTypeChange() {
        const select = this.typeSelectTarget;
        const serviceId = select.value;
        const selectedOption = select.options[select.selectedIndex];
        const tooltip = selectedOption?.dataset?.tooltip ?? '';
        if (this.hasTypeTooltipTarget) {
            this.typeTooltipTarget.textContent = tooltip;
        }

        if (!serviceId) {
            if (this.hasInputsContainerTarget) {
                this.inputsContainerTarget.innerHTML = '';
            }
            return;
        }

        const url = this.drawInputsUrlValue.replace('__SERVICE__', encodeURIComponent(serviceId));
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(`HTTP ${response.status}`))))
            .then((payload) => {
                if (this.hasInputsContainerTarget) {
                    this.inputsContainerTarget.innerHTML = Array.isArray(payload) ? payload[0] ?? '' : '';
                }
            })
            .catch(() => {
                if (this.hasInputsContainerTarget) {
                    const alert = document.createElement('div');
                    alert.className = 'alert alert-danger';
                    alert.setAttribute('role', 'alert');
                    alert.textContent = this.failureMessageValue;
                    this.inputsContainerTarget.replaceChildren(alert);
                }
            });
    }

    onUnlimitedChange() {
        if (!this.hasMaxUsageWrapTarget) {
            return;
        }
        this.maxUsageWrapTarget.style.display = this.unlimitedCheckTarget.checked ? 'none' : '';
    }

    onPostageChange() {
        if (!this.hasPostageWrapTarget) {
            return;
        }
        this.postageWrapTarget.style.display = this.postageCheckTarget.checked ? '' : 'none';
    }

    onConditionTypeChange() {
        const select = this.conditionTypeSelectTarget;
        const conditionId = select.value;
        const selectedOption = select.options[select.selectedIndex];
        if (this.hasConditionTooltipTarget) {
            this.conditionTooltipTarget.textContent = selectedOption?.dataset?.tooltip ?? '';
        }

        if (!conditionId) {
            this.clearConditionInputs();
            return;
        }

        if (!this.hasReadInputsUrlValue) {
            return;
        }

        const url = this.readInputsUrlValue.replace('__CONDITION__', encodeURIComponent(conditionId));
        fetch(url, { credentials: 'same-origin' })
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(`HTTP ${response.status}`))))
            .then((html) => this.renderConditionInputs(html))
            .catch(() => this.showConditionLoadFailure());
    }

    saveCondition() {
        // A second click while the first request runs would add the condition twice.
        if (!this.hasSaveConditionUrlValue || this.conditionChangePending) {
            return;
        }

        const formData = new FormData();
        const conditionServiceId = this.conditionTypeSelectTarget.value;
        if (!conditionServiceId) {
            return;
        }
        if (
            conditionServiceId === this.constructor.everyoneServiceId
            && this.hasEveryoneConfirmValue
            && !window.confirm(this.everyoneConfirmValue)
        ) {
            return;
        }

        formData.append('categoryCondition', conditionServiceId);
        formData.append('_token', backOfficeToken());

        const inputs = this.conditionInputsTarget.querySelectorAll('input, select, textarea');
        inputs.forEach((input) => {
            // A checkbox or a radio button speaks only when ticked: the other buttons of a radio
            // group would overwrite the ticked one with their own value.
            if ((input.type === 'checkbox' || input.type === 'radio') && !input.checked) {
                return;
            }
            if (!input.name) {
                return;
            }
            if (input.tagName === 'SELECT' && input.multiple) {
                // `.value` of a multiple select is its first selected option only.
                Array.from(input.selectedOptions).forEach((option) => formData.append(input.name, option.value));
                return;
            }
            formData.append(input.name, input.value);
        });

        this.lockConditionChanges(true);
        fetch(this.saveConditionUrlValue, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData,
        })
            .then((response) => (response.ok ? response.text() : this.refuse(response)))
            .then(() => {
                this.hideConditionAlert();
                return this.refreshSummaries();
            })
            .catch((error) => this.showConditionAlert(this.sentenceOf(error)))
            .finally(() => this.lockConditionChanges(false));
    }

    lockConditionChanges(locked) {
        this.conditionChangePending = locked;
        if (this.hasConditionSaveBtnTarget) {
            this.conditionSaveBtnTarget.disabled = locked;
        }
    }

    /**
     * A refused request rejects with the sentence the server wrote for the administrator
     * (a 400 carries it as plain text), or with the generic message when there is none.
     */
    refuse(response) {
        return response.text().then((text) => {
            const sentence = text.trim();
            const readable = response.status === 400 && sentence !== '' && !sentence.startsWith('<');

            return Promise.reject(new Error(readable ? sentence : this.failureMessageValue));
        });
    }

    /**
     * The sentence of a refusal; a request that never reached the server (a TypeError of fetch)
     * has none, and gets the generic message.
     */
    sentenceOf(error) {
        return error instanceof TypeError ? '' : error.message;
    }

    showConditionAlert(message) {
        if (!this.hasConditionAlertTarget) {
            return;
        }
        this.conditionAlertTarget.textContent = message || this.failureMessageValue;
        this.conditionAlertTarget.classList.remove('d-none');
    }

    /** Emptied, so that the fields of another condition are not taken for those that did not come. */
    showConditionLoadFailure() {
        this.clearConditionInputs();
        this.showConditionAlert(this.failureMessageValue);
    }

    hideConditionAlert() {
        if (this.hasConditionAlertTarget) {
            this.conditionAlertTarget.classList.add('d-none');
        }
    }

    deleteCondition(conditionIndex) {
        // Conditions are deleted by position: a second request sent before the list is
        // redrawn would delete the condition that moved into that position.
        if (!this.hasDeleteConditionUrlValue || this.conditionChangePending) {
            return;
        }

        if (this.hasDeleteConfirmValue && !window.confirm(this.deleteConfirmValue)) {
            return;
        }

        const url = this.deleteConditionUrlValue.replace('888888', String(conditionIndex));
        this.lockConditionChanges(true);
        fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: tokenBody().toString(),
        })
            .then((response) => (response.ok ? response.text() : this.refuse(response)))
            .then(() => this.refreshSummaries())
            .catch((error) => this.showConditionAlert(this.sentenceOf(error)))
            .finally(() => this.lockConditionChanges(false));
    }

    editCondition(serviceId, index) {
        if (!this.hasUpdateInputsUrlValue) {
            return;
        }

        const url = this.updateInputsUrlValue.replace('888888', String(index));
        fetch(url, { credentials: 'same-origin' })
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(`HTTP ${response.status}`))))
            .then((html) => {
                this.conditionTypeSelectTarget.value = serviceId;
                this.conditionTooltipTarget.textContent = this.conditionTypeSelectTarget.selectedOptions[0]?.dataset?.tooltip ?? '';
                this.renderConditionInputs(html);
            })
            .catch(() => this.showConditionLoadFailure());
    }

    refreshSummaries() {
        if (!this.hasSummariesUrlValue) {
            return;
        }

        // Returned so that a save or a deletion stays locked until the list is redrawn.
        return fetch(this.summariesUrlValue, { credentials: 'same-origin' })
            .then((response) => (response.ok ? response.text() : this.refuse(response)))
            .then((html) => {
                if (this.hasConditionsListTarget) {
                    this.conditionsListTarget.innerHTML = html;
                    this.attachConditionListeners();
                }
                this.hideConditionAlert();
                this.clearConditionInputs();
                this.conditionTypeSelectTarget.value = '';
                if (this.hasConditionTooltipTarget) {
                    this.conditionTooltipTarget.textContent = '';
                }
            })
            .catch((error) => {
                // The change is saved and only its display failed. The fields would add it a second time, and the
                // buttons of the old list name positions that may have moved: neither is left to click.
                this.clearConditionInputs();
                this.conditionTypeSelectTarget.value = '';
                if (this.hasConditionsListTarget) {
                    this.conditionsListTarget.innerHTML = '';
                }
                this.showConditionAlert(this.sentenceOf(error));
            });
    }

    renderConditionInputs(html) {
        this.hideConditionAlert();
        if (this.hasConditionInputsTarget) {
            this.conditionInputsTarget.innerHTML = html;
        }
        if (this.hasConditionSaveBtnTarget) {
            this.conditionSaveBtnTarget.classList.remove('d-none');
        }
    }

    clearConditionInputs() {
        if (this.hasConditionInputsTarget) {
            this.conditionInputsTarget.innerHTML = '';
        }
        if (this.hasConditionSaveBtnTarget) {
            this.conditionSaveBtnTarget.classList.add('d-none');
        }
    }

    attachConditionListeners() {
        if (!this.hasConditionsListTarget) {
            return;
        }

        this.conditionsListTarget.querySelectorAll('.bo-action--delete').forEach((button) => {
            button.addEventListener('click', () => {
                const index = button.dataset.conditionIndex;
                if (index !== undefined) {
                    this.deleteCondition(Number.parseInt(index, 10));
                }
            });
        });

        this.conditionsListTarget.querySelectorAll('.bo-action--edit').forEach((button) => {
            button.addEventListener('click', () => {
                const serviceId = button.dataset.conditionServiceId;
                const index = button.dataset.conditionIndex;
                if (serviceId && index !== undefined) {
                    this.editCondition(serviceId, Number.parseInt(index, 10));
                }
            });
        });
    }
}
