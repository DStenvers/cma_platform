/**
 * lib-message static: de server schrijft de opmaak al, het component bouwt niets. Een sluitknop in die opmaak sluit het bericht.
 *
 * Run: node tests/js/run.js lib-message-static
 */
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const BRON = fs.readFileSync(path.join(__dirname, '..', '..', '..', 'library', 'webcomponents', 'lib-message.js'), 'utf8');

async function pagina(html) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', url: 'http://localhost/' });
    const win = dom.window;
    if (win.document.readyState === 'loading') {
        await new Promise((klaar) => win.document.addEventListener('DOMContentLoaded', klaar, { once: true }));
    }
    const s = win.document.createElement('script');
    s.textContent = BRON;
    win.document.body.appendChild(s);
    win.document.body.insertAdjacentHTML('beforeend', html);
    return win;
}

const OPMAAK = '<div class="lib-message lib-message--info"><span class="lib-message__icon"></span><div class="lib-message__content"><p id="tekst">Status</p></div>'
    + '<div class="lib-message__actions">KNOP</div></div>';

test('static: de opmaak van de server blijft staan', async () => {
    const win = await pagina('<lib-message type="info" static>' + OPMAAK.replace('KNOP', '') + '</lib-message>');
    assert.waar(!!win.document.getElementById('tekst'), 'eigen inhoud blijft');
    assert.gelijk(win.document.querySelectorAll('.lib-message').length, 1);
});

test('static met sluitknop: klik sluit het bericht en meldt lib-message-close', async () => {
    const win = await pagina('<lib-message type="info" static closable>'
        + OPMAAK.replace('KNOP', '<button class="lib-message__close" type="button" aria-label="Sluiten"></button>') + '</lib-message>');
    let gemeld = 0;
    win.document.addEventListener('lib-message-close', () => gemeld++);
    win.document.querySelector('.lib-message__close').click();
    // close() wacht op het einde van de animatie; jsdom speelt die niet af.
    win.document.querySelector('.lib-message').dispatchEvent(new win.Event('animationend'));
    assert.gelijk(win.document.querySelectorAll('lib-message').length, 0);
    assert.gelijk(gemeld, 1);
});
