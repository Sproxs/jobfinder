import { Controller } from '@hotwired/stimulus';

/*
 * Meldung des neuen Designs (#346): „Schließen“ gibt es nur mit JavaScript, ohne bleibt die Meldung stehen.
 */
export default class extends Controller {
    static targets = ['schliessen'];

    connect() {
        this.schliessenTarget.hidden = false;
    }

    schliessen() {
        this.element.remove();
    }
}
