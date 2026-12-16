import { Controller } from '@hotwired/stimulus';

/*
 * Lädt den umgebenden Turbo-Frame nach einigen Sekunden neu (#215): solange ein Anschreiben entworfen wird, bis der
 * Entwurf da ist. Steht das Element nach dem Nachladen nicht mehr im Frame (Entwurf fertig oder gescheitert), endet es.
 * Ohne JavaScript bleibt der Link „Seite neu laden“.
 */
export default class extends Controller {
    static values = { url: String, sekunden: { type: Number, default: 3 } };

    connect() {
        this.zeitgeber = setTimeout(() => this.nachladen(), this.sekundenValue * 1000);
    }

    disconnect() {
        clearTimeout(this.zeitgeber);
    }

    nachladen() {
        const frame = this.element.closest('turbo-frame');
        if (!frame) {
            return;
        }
        if (frame.getAttribute('src') === this.urlValue) {
            frame.reload();
        } else {
            frame.src = this.urlValue;
        }
    }
}
