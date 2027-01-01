import { Controller } from '@hotwired/stimulus';

/*
 * Kontomenü des neuen Designs (#346): ein <details>, das ohne JavaScript auf- und zugeht. Mit JavaScript schließt es
 * zusätzlich bei Escape und bei einem Klick daneben.
 */
export default class extends Controller {
    connect() {
        this.klickDaneben = (event) => {
            if (this.element.open && !this.element.contains(event.target)) {
                this.element.open = false;
            }
        };
        this.taste = (event) => {
            if (this.element.open && event.key === 'Escape') {
                this.element.open = false;
                this.element.querySelector('summary')?.focus();
            }
        };
        document.addEventListener('click', this.klickDaneben);
        document.addEventListener('keydown', this.taste);
    }

    disconnect() {
        document.removeEventListener('click', this.klickDaneben);
        document.removeEventListener('keydown', this.taste);
    }
}
