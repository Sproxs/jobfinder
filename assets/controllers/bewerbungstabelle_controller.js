import { Controller } from '@hotwired/stimulus';

/*
 * Tabelle der Bewerbungen (#329): sortiert per Klick auf einen Spaltenkopf (auch per Tastatur, mit `aria-sort`) oder
 * über die Auswahl (schmale Bildschirme), filtert beim Tippen nach Firma, Tätigkeit und Ansprechpartner und blendet
 * mit dem Häkchen Abgeschlossene aus. Alles im Browser, nichts geht an den Server (F5). Ohne JavaScript steht die
 * ganze Tabelle da, neueste zuerst.
 */
export default class extends Controller {
    static targets = ['zeile', 'koerper', 'kopf', 'suche', 'auswahl', 'ohneAbgeschlossene', 'zahl', 'keinFund', 'nurMitSkript', 'nurOhneSkript'];

    connect() {
        this.nurMitSkriptTargets.forEach((element) => { element.hidden = false; });
        this.nurOhneSkriptTargets.forEach((element) => { element.hidden = true; });
        this.sortierer = new Intl.Collator('de', { sensitivity: 'base', numeric: true });
        this.filtern();
    }

    // Klick auf einen Spaltenkopf: dieselbe Spalte wechselt die Richtung, eine andere beginnt aufsteigend (Datum: neueste zuerst)
    sortieren(event) {
        const kopf = event.currentTarget.closest('th');
        const bisher = kopf.getAttribute('aria-sort');
        let richtung;
        if (bisher === 'ascending') {
            richtung = 'absteigend';
        } else if (bisher === 'descending') {
            richtung = 'aufsteigend';
        } else {
            richtung = kopf.dataset.art === 'datum' ? 'absteigend' : 'aufsteigend';
        }
        this.anwenden(kopf.dataset.spalte, richtung);
    }

    auswaehlen() {
        const [spalte, richtung] = this.auswahlTarget.value.split(':');
        this.anwenden(spalte, richtung);
    }

    anwenden(spalte, richtung) {
        const index = this.kopfTargets.findIndex((kopf) => kopf.dataset.spalte === spalte);
        if (index < 0 || !this.hasKoerperTarget) {
            return;
        }
        const art = this.kopfTargets[index].dataset.art;
        const faktor = richtung === 'absteigend' ? -1 : 1;
        const zeilen = [...this.zeileTargets];
        // Array.prototype.sort ist stabil: bei Gleichstand bleibt die bisherige Reihenfolge
        zeilen.sort((a, b) => this.vergleichen(this.wert(a, index), this.wert(b, index), art, faktor));
        zeilen.forEach((zeile) => this.koerperTarget.appendChild(zeile));

        this.kopfTargets.forEach((kopf, i) => {
            if (i === index) {
                kopf.setAttribute('aria-sort', richtung === 'absteigend' ? 'descending' : 'ascending');
            } else {
                kopf.removeAttribute('aria-sort');
            }
        });
        if (this.hasAuswahlTarget) {
            this.auswahlTarget.value = `${spalte}:${richtung}`;
        }
    }

    wert(zeile, index) {
        return zeile.cells[index].dataset.wert ?? '';
    }

    // Datum als ISO-Text (Y-m-d H:i:s) vergleichbar, Text nach deutscher Reihenfolge. Leere Werte (z. B. „eintragen“,
    // „nicht lesbar“) stehen in beiden Richtungen am Ende, deshalb wirkt der Faktor der Richtung nur auf gefüllte Werte.
    vergleichen(a, b, art, faktor) {
        if (a === '' || b === '') {
            return (a === '') - (b === '');
        }
        if (art === 'datum') {
            return faktor * (a < b ? -1 : (a > b ? 1 : 0));
        }

        return faktor * this.sortierer.compare(a, b);
    }

    filtern() {
        const suche = this.hasSucheTarget ? this.sucheTarget.value.trim().toLocaleLowerCase('de') : '';
        const ohneAbgeschlossene = this.hasOhneAbgeschlosseneTarget && this.ohneAbgeschlosseneTarget.checked;
        let sichtbar = 0;
        this.zeileTargets.forEach((zeile) => {
            const passt = (suche === '' || zeile.dataset.suche.includes(suche))
                && !(ohneAbgeschlossene && zeile.dataset.abgeschlossen === '1');
            zeile.hidden = !passt;
            if (passt) {
                sichtbar += 1;
            }
        });

        if (this.hasZahlTarget) {
            this.zahlTarget.textContent = `${sichtbar.toLocaleString('de-DE')} ${sichtbar === 1 ? 'Bewerbung' : 'Bewerbungen'}`;
        }
        if (this.hasKeinFundTarget) {
            this.keinFundTarget.hidden = sichtbar > 0 || this.zeileTargets.length === 0;
        }
    }
}
