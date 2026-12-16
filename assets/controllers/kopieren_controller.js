import { Controller } from '@hotwired/stimulus';

/*
 * Knopf „Kopieren“ am Anschreiben (#215): kopiert den Text aus dem Textfeld in die Zwischenablage, auch ungespeicherte
 * Änderungen. Der Knopf erscheint nur mit JavaScript.
 */
export default class extends Controller {
    static targets = ['quelle', 'knopf', 'meldung'];

    connect() {
        this.knopfTarget.hidden = false;
    }

    async kopieren() {
        const text = this.quelleTarget.value;
        try {
            await navigator.clipboard.writeText(text);
            this.melden('Kopiert.');
        } catch (e) {
            // Ohne Zugriff auf die Zwischenablage (z. B. ohne HTTPS): Text markieren, Kopieren per Tastatur
            this.quelleTarget.focus();
            this.quelleTarget.select();
            this.melden('Text markiert, kopier ihn mit Strg+C bzw. Cmd+C.');
        }
    }

    melden(text) {
        this.meldungTarget.textContent = text;
        clearTimeout(this.zeitgeber);
        this.zeitgeber = setTimeout(() => { this.meldungTarget.textContent = ''; }, 4000);
    }

    disconnect() {
        clearTimeout(this.zeitgeber);
    }
}
