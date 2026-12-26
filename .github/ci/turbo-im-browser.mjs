// Prüft im echten Browser, dass Turbo und Stimulus laufen (#183): Ein Klick auf einen Link wechselt
// die Seite ohne Neuladen. Nur für die CI (Job „prod“ in .github/workflows/ci.yml), lokal geht es
// genauso gegen jede laufende Instanz.
//
// Aufruf: node .github/ci/turbo-im-browser.mjs <url der Startseite> <pfad des Links> <text der Zielseite> <screenshot.png>
// Umgebung: CHROME (Standard google-chrome), CHROME_ARGS (zusätzliche Argumente, eines pro Zeile).
//
// Ohne Abhängigkeiten: Chrome headless, gesteuert über das DevTools-Protokoll auf einer Pipe
// (--remote-debugging-pipe: Befehle auf FD 3, Antworten auf FD 4, je mit NUL abgeschlossen).

import { spawn } from 'node:child_process';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [url, linkPfad, zieltext, screenshot] = process.argv.slice(2);
if (!url || !linkPfad || !zieltext || !screenshot) {
    console.error('Aufruf: turbo-im-browser.mjs <url> <pfad des Links> <text der Zielseite> <screenshot.png>');
    process.exit(2);
}

const chrome = spawn(process.env.CHROME || 'google-chrome', [
    '--headless=new',
    '--no-sandbox',
    '--disable-gpu',
    '--no-first-run',
    `--user-data-dir=${mkdtempSync(join(tmpdir(), 'turbo-im-browser-'))}`,
    '--window-size=1280,800',
    '--remote-debugging-pipe',
    ...(process.env.CHROME_ARGS || '').split('\n').map((a) => a.trim()).filter(Boolean),
    'about:blank',
], { stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe'] });

const offen = new Map();
const ereignisse = [];
let naechsteId = 1;
let puffer = Buffer.alloc(0);

chrome.stdio[4].on('data', (stueck) => {
    puffer = Buffer.concat([puffer, stueck]);
    let ende;
    while ((ende = puffer.indexOf(0)) !== -1) {
        const nachricht = JSON.parse(puffer.subarray(0, ende).toString('utf8'));
        puffer = puffer.subarray(ende + 1);
        if (nachricht.id && offen.has(nachricht.id)) {
            const { resolve, reject } = offen.get(nachricht.id);
            offen.delete(nachricht.id);
            nachricht.error ? reject(new Error(JSON.stringify(nachricht.error))) : resolve(nachricht.result);
        } else if (nachricht.method) {
            ereignisse.push(nachricht);
        }
    }
});

function senden(method, params = {}, sessionId = undefined) {
    const id = naechsteId++;
    chrome.stdio[3].write(JSON.stringify({ id, method, params, sessionId }) + '\0');
    return new Promise((resolve, reject) => offen.set(id, { resolve, reject }));
}

const pause = (ms) => new Promise((r) => setTimeout(r, ms));

async function warten(beschreibung, bedingung, ms = 15000) {
    const bis = Date.now() + ms;
    while (Date.now() < bis) {
        if (await bedingung()) return;
        await pause(100);
    }
    throw new Error(`Zeitüberschreitung: ${beschreibung}`);
}

let sessionId;
const auswerten = async (ausdruck) => {
    const { result, exceptionDetails } = await senden('Runtime.evaluate', { expression: ausdruck, returnByValue: true }, sessionId);
    if (exceptionDetails) throw new Error(`${ausdruck}: ${exceptionDetails.text}`);
    return result.value;
};

async function pruefen() {
    const { targetId } = await senden('Target.createTarget', { url: 'about:blank' });
    ({ sessionId } = await senden('Target.attachToTarget', { targetId, flatten: true }));
    await senden('Page.enable', {}, sessionId);
    await senden('Runtime.enable', {}, sessionId);

    // Das leere Tab (about:blank) feuert selbst ein load-Ereignis, das je nach Last des Runners erst
    // nach Page.enable eintrifft. Erst abwarten, bis es durch ist, dann nur noch Ereignisse ab dem
    // Aufruf der Startseite zählen. Sonst meldet die Prüfung zwei Ladevorgänge, obwohl Turbo den
    // Seitenwechsel ohne Neuladen übernommen hat.
    await warten('leeres Tab geladen', () => auswerten("location.href === 'about:blank' && document.readyState === 'complete'"));
    ereignisse.length = 0;

    await senden('Page.navigate', { url }, sessionId);
    await warten('Startseite geladen', () => ereignisse.some((e) => e.method === 'Page.loadEventFired'));

    // Turbo startet aus dem Stimulus-Controller von symfony/ux-turbo (controllers.json, fetch eager):
    // window.Turbo gibt es also nur, wenn auch Stimulus läuft.
    await warten('Turbo gestartet', () => auswerten('Boolean(window.Turbo && window.Turbo.session && window.Turbo.session.started)'));

    // Merker im window: Er überlebt nur einen Seitenwechsel ohne Neuladen.
    const geklickt = await auswerten(`(() => {
        window.ohneNeuladen = true;
        const link = document.querySelector('a[href="${linkPfad}"]');
        if (!link) return false;
        link.click();
        return true;
    })()`);
    if (!geklickt) throw new Error(`Kein Link auf ${linkPfad}`);

    await warten(`Seite ${linkPfad} angezeigt`, () => auswerten(
        `location.pathname === ${JSON.stringify(linkPfad)} && document.body.textContent.includes(${JSON.stringify(zieltext)})`,
    ));
    if ((await auswerten('window.ohneNeuladen === true')) !== true) {
        throw new Error('Die Seite wurde neu geladen, Turbo hat den Seitenwechsel nicht übernommen');
    }
    const ladevorgaenge = ereignisse.filter((e) => e.method === 'Page.loadEventFired').length;
    if (ladevorgaenge !== 1) {
        const navigationen = ereignisse.filter((e) => e.method === 'Page.frameNavigated' && !e.params.frame.parentId)
            .map((e) => e.params.frame.url);
        throw new Error(`${ladevorgaenge} Ladevorgänge statt einem (Navigationen: ${navigationen.join(', ') || 'keine'})`);
    }

    const { data } = await senden('Page.captureScreenshot', { format: 'png' }, sessionId);
    writeFileSync(screenshot, Buffer.from(data, 'base64'));

    const fehler = ereignisse.filter((e) => e.method === 'Runtime.exceptionThrown'
        || (e.method === 'Runtime.consoleAPICalled' && e.params.type === 'error'));
    if (fehler.length > 0) throw new Error(`JavaScript-Fehler: ${JSON.stringify(fehler.map((e) => e.params))}`);

    console.log(`Turbo läuft: ${url} -> ${linkPfad} ohne Neuladen (Screenshot: ${screenshot})`);
}

let code = 0;
try {
    await pruefen();
} catch (e) {
    console.error(e.message);
    code = 1;
} finally {
    chrome.kill();
}
process.exit(code);
