import { Controller } from '@hotwired/stimulus';

/*
 * Prüft auf der Seite „Unterlagen“ (#211) die Größe der gewählten Datei schon im Browser.
 *
 * Dateien über dem Body-Limit von nginx (client_max_body_size) kämen nie bei PHP an, der Jobsuchende sähe nur
 * eine Fehlerseite. Deshalb lehnt die Seite alles über der Grenze je Datei (10 MB) vorher ab, mit derselben
 * Meldung wie der Server: Grenze und belegter Platz.
 */
export default class extends Controller {
    static targets = ['feld', 'hinweis'];
    static values = { max: Number, meldung: String };

    connect() {
        this.abschicken = this.abschicken.bind(this);
        this.element.addEventListener('submit', this.abschicken);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.abschicken);
    }

    pruefen() {
        const zuGross = this.zuGross();
        this.hinweisTarget.textContent = zuGross ? this.meldungValue : '';
        this.hinweisTarget.hidden = !zuGross;
        this.feldTarget.setAttribute('aria-invalid', zuGross ? 'true' : 'false');

        return !zuGross;
    }

    abschicken(event) {
        if (!this.pruefen()) {
            event.preventDefault();
            this.feldTarget.focus();
        }
    }

    zuGross() {
        return Array.from(this.feldTarget.files ?? []).some((datei) => datei.size > this.maxValue);
    }
}
