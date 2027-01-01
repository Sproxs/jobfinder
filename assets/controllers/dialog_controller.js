import { Controller } from '@hotwired/stimulus';

/*
 * Öffnet einen Dialog des neuen Designs (#346). Der Auslöser ist ein Link auf eine eigene Seite; ohne JavaScript
 * führt er dorthin, mit JavaScript öffnet er den Dialog auf der Seite.
 */
export default class extends Controller {
    oeffnen(event) {
        const dialog = document.getElementById(event.params.ziel);
        if (!(dialog instanceof HTMLDialogElement)) {
            return;
        }
        event.preventDefault();
        dialog.showModal();
    }
}
