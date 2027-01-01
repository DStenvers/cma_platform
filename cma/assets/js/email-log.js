/**
 * E-mail log: the mail window.
 *
 * A record of the form emaillog opens as a message in a lib-dialog, laid out like a mail program: a command bar (resend, forward,
 * print, delete), the subject, sender, recipients and attachments, and below that the mail as it was sent. Everything goes through
 * api/email-actions.php (Cma\Services\EmailLogService).
 *
 * The mail itself is shown in an iframe without allow-scripts: its styles stay inside and its scripts do not run.
 * allow-same-origin is only there for printing.
 */
(function() {
    'use strict';

    window.CMA = window.CMA || {};

    const FORM = 'emaillog';
    const STATUS = {
        sent: { text: 'Verzonden', css: 'ok' },
        simulated: { text: 'Gesimuleerd, niet echt verzonden', css: 'warn' },
        error: { text: 'Niet verzonden', css: 'error' },
        bounced: { text: 'Geweigerd door de mailserver', css: 'error' }   // set by the site, from its mail provider
    };

    /** Create an element; text always goes in as text, never as HTML. */
    function el(tag, css, text) {
        const node = document.createElement(tag);
        if (css) node.className = css;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function button(css, icon, text, onClick) {
        const btn = el('button', css);
        btn.type = 'button';
        if (icon) btn.appendChild(el('span', 'lnr ' + icon));
        btn.title = text;   // the text is hidden on a phone
        btn.setAttribute('aria-label', text);
        btn.appendChild(el('span', 'btn-text', text));
        btn.addEventListener('click', onClick);
        return btn;
    }

    /** POST an action; always resolves to {success, error, ...}. */
    async function post(data) {
        try {
            const response = await fetch('/cma/api/email-actions.php', { method: 'POST', body: new URLSearchParams(data) });
            const answer = await response.json();
            return answer.success ? answer : Object.assign(answer, { success: false, error: answer.error || 'Onbekende fout' });
        } catch (e) {
            return { success: false, error: 'De server gaf geen leesbaar antwoord (' + e.message + ')' };
        }
    }

    function refreshList() {
        const controller = CMA.FormController && CMA.FormController.getController ? CMA.FormController.getController() : null;
        if (controller) controller.loadList(true);
    }

    /** Say what really happened: on a test or local site a mail does not reach its recipients. */
    function reportSent(answer, done) {
        const warnings = answer.warnings || [];
        if (answer.mode === 'simulated') {
            warnings.unshift('Lokale omgeving: de e-mail is gesimuleerd en niet echt verzonden');
        } else if (answer.mode === 'test') {
            warnings.unshift('Testomgeving: de e-mail is naar de beheerder gestuurd, niet naar de ontvangers');
        }
        if (warnings.length) {
            libToast.warning(warnings.join('. '));
        } else {
            libToast.success(done);
        }
        refreshList();
    }

    async function resend(id, message) {
        let question = 'Wil je deze e-mail opnieuw verzenden?';
        if (message) {
            // libConfirm shows a text with <...> as HTML, so "Name <address>" is written as "Name (address)"
            const plain = (addresses) => addresses.replace(/<([^<>]*)>/g, '($1)').replace(/[<>]/g, '');
            question = 'Deze e-mail opnieuw verzenden aan ' + plain(message.to) + (message.cc ? ', met CC aan ' + plain(message.cc) : '') + '?'
                + (message.bcc ? ' De BCC krijgt hem niet opnieuw.' : '');
        }
        const ok = await libConfirm(question, {
            title: 'E-mail opnieuw verzenden', confirmText: 'Verzenden', cancelText: 'Annuleren', type: 'info'
        });
        if (!ok) return;
        const answer = await post({ action: 'resend', id: id });
        if (answer.success) {
            reportSent(answer, 'E-mail opnieuw verzonden');
        } else {
            libToast.error('Opnieuw verzenden is niet gelukt: ' + answer.error);
        }
    }

    async function remove(id, dialog) {
        const ok = await libConfirm('Deze e-mail uit de log verwijderen?', {
            title: 'E-mail verwijderen', confirmText: 'Verwijderen', cancelText: 'Annuleren', type: 'danger'
        });
        if (!ok) return;
        const answer = await post({ action: 'delete', id: id });
        if (answer.success) {
            dialog.close();
            libToast.success('E-mail verwijderd');
            refreshList();
        } else {
            libToast.error('Verwijderen is niet gelukt: ' + answer.error);
        }
    }

    function formatDate(value) {
        const m = /^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d)/.exec(value);
        if (!m) return value;
        return new Date(+m[1], m[2] - 1, +m[3], +m[4], +m[5]).toLocaleString('nl-NL',
            { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function formatSize(bytes) {
        return bytes < 1048576 ? Math.max(1, Math.round(bytes / 1024)) + ' kB' : (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB';
    }

    function initials(name) {
        const words = name.replace(/@.*/, '').split(/[^\p{L}\p{N}]+/u).filter(Boolean);
        return ((words[0] || '?').charAt(0) + (words.length > 1 ? words[words.length - 1].charAt(0) : '')).toUpperCase();
    }

    /** The favicon when the organisation itself is the sender, otherwise (or when the site has none) the initials of the sender. */
    function avatar(message) {
        const node = el('span', 'mail-window__avatar', initials(message.fromName || message.from));
        node.setAttribute('aria-hidden', 'true');
        if (message.fromCompany) {
            const icon = el('img');
            icon.alt = '';
            icon.addEventListener('load', () => {
                node.classList.add('mail-window__avatar--icon');
                node.replaceChildren(icon);
            });
            icon.src = '/favicon.ico';
        }
        return node;
    }

    function escapeHtml(text) {
        return String(text).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    }

    /** The mail as a document of its own: links open in a new tab, and the header lines appear on paper only. */
    function mailDocument(message) {
        const lines = [['Van', sender(message)], ['Verzonden', formatDate(message.date)], ['Aan', message.to], ['CC', message.cc], ['Onderwerp', message.subject]]
            .filter((line) => line[1]).map((line) => '<div>' + line[0] + ': ' + escapeHtml(line[1]) + '</div>').join('');
        return '<!DOCTYPE html><meta charset="utf-8"><base href="' + escapeHtml(location.origin) + '/" target="_blank">'
            + '<style>body{font-family:Arial,sans-serif;font-size:14px;margin:16px 20px}.cma-print-head{display:none}'
            + '@media print{.cma-print-head{display:block;border-bottom:1px solid #000;padding-bottom:8px;margin-bottom:12px}}</style>'
            + '<div class="cma-print-head">' + lines + '</div>' + message.body;
    }

    function sender(message) {
        return message.fromName && message.fromName !== message.from ? message.fromName + ' <' + message.from + '>' : message.from;
    }

    function addressLine(label, value) {
        const line = el('div', 'mail-window__line');
        line.appendChild(el('span', 'mail-window__label', label));
        line.appendChild(el('span', 'mail-window__value', value));
        return line;
    }

    /** The forward panel above the mail; closed until 'Doorsturen' is clicked. */
    function forwardPanel(message) {
        const form = el('form', 'mail-window__forward');
        form.hidden = true;
        form.noValidate = true;

        const to = el('input');
        to.type = 'text';
        to.name = 'to';
        to.placeholder = 'naam@voorbeeld.nl, tweede@voorbeeld.nl';
        const note = el('textarea');
        note.name = 'note';
        note.rows = 4;
        const error = el('div', 'mail-window__forward-error');
        error.setAttribute('role', 'alert');

        [['Aan', to], ['Bericht', note]].forEach(([text, field]) => {
            const label = el('label', 'mail-window__field');
            label.appendChild(el('span', 'mail-window__label', text));
            label.appendChild(field);
            form.appendChild(label);
        });
        form.appendChild(error);

        const send = button('btn-primary', '', 'Doorsturen', () => {});
        send.type = 'submit';
        const buttons = el('div', 'mail-window__forward-buttons');
        buttons.appendChild(button('btn-cancel', '', 'Annuleren', () => { form.hidden = true; }));
        buttons.appendChild(send);
        form.appendChild(buttons);

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (send.disabled) return;
            error.textContent = '';
            send.disabled = true;
            const answer = await post({ action: 'forward', id: message.id, to: to.value, note: note.value });
            send.disabled = false;
            if (!answer.success) {
                error.textContent = answer.error;
                to.focus();
                return;
            }
            form.reset();
            form.hidden = true;
            reportSent(answer, 'E-mail doorgestuurd');
        });
        return form;
    }

    function render(root, dialog, message) {
        const status = STATUS[message.status] || { text: message.status, css: 'warn' };
        const frame = el('iframe', 'mail-window__body');
        const forward = forwardPanel(message);

        const bar = el('div', 'mail-window__bar');
        bar.appendChild(button('mail-window__command', 'lnr-paper-plane', 'Opnieuw verzenden', () => resend(message.id, message)));
        bar.appendChild(button('mail-window__command', 'lnr-arrow-right', 'Doorsturen', () => {
            forward.hidden = false;
            forward.elements.to.focus();
        }));
        bar.appendChild(button('mail-window__command', 'lnr-print', 'Afdrukken', () => frame.contentWindow.print()));
        bar.appendChild(button('mail-window__command mail-window__command--delete', 'lnr-trash', 'Verwijderen', () => remove(message.id, dialog)));

        const head = el('div', 'mail-window__head');
        const top = el('div', 'mail-window__top');
        top.appendChild(el('div', 'mail-window__subject', message.subject || '(geen onderwerp)'));
        const meta = el('div', 'mail-window__meta');
        if (message.user) meta.appendChild(el('span', 'mail-window__user', message.user));
        meta.appendChild(el('span', 'mail-window__date', formatDate(message.date)));
        meta.appendChild(el('span', 'mail-window__status mail-window__status--' + status.css, status.text));
        top.appendChild(meta);
        head.appendChild(top);
        const row = el('div', 'mail-window__sender');
        row.appendChild(avatar(message));
        const names = el('div', 'mail-window__names');
        names.appendChild(el('div', 'mail-window__from', sender(message)));
        const to = el('div', 'mail-window__recipients');
        [['Aan', message.to], ['CC', message.cc], ['BCC', message.bcc]].forEach(([label, value]) => {
            if (value) to.appendChild(addressLine(label, value));
        });
        names.appendChild(to);
        row.appendChild(names);
        head.appendChild(row);

        if (message.error) head.appendChild(el('div', 'mail-window__error', message.error));

        if (message.attachments.length) {
            const list = el('div', 'mail-window__attachments');
            message.attachments.forEach((file) => {
                const chip = el('span', 'mail-window__attachment' + (file.available ? '' : ' mail-window__attachment--gone'));
                chip.appendChild(el('span', 'lnr lnr-paperclip'));
                chip.appendChild(el('span', '', file.name));
                chip.appendChild(el('span', 'mail-window__size', file.available ? formatSize(file.size) : 'niet meer aanwezig'));
                list.appendChild(chip);
            });
            head.appendChild(list);
        }

        frame.title = 'Inhoud van de e-mail';
        frame.setAttribute('sandbox', 'allow-same-origin allow-modals allow-popups allow-popups-to-escape-sandbox');
        frame.srcdoc = mailDocument(message);

        root.replaceChildren(bar, head, forward, frame);
    }

    /** Open one logged e-mail in the mail window. */
    async function open(id) {
        document.querySelectorAll('lib-dialog.mail-dialog').forEach((other) => other.remove());

        const dialog = document.createElement('lib-dialog');
        dialog.className = 'mail-dialog';
        dialog.setAttribute('heading', 'E-mail');
        dialog.setAttribute('width', '960px');
        dialog.setAttribute('height', '88vh');
        const root = el('div', 'mail-window');
        root.tabIndex = 0;   // takes the focus at opening, so Enter does not press a command
        root.appendChild(el('div', 'mail-window__loading', 'E-mail laden…'));
        dialog.appendChild(root);
        document.body.appendChild(dialog);

        dialog.addEventListener('dialog-close', (e) => {
            if (e.target !== dialog) return;
            document.dispatchEvent(new CustomEvent('sidepanel-closed'));   // the list drops its active row
            if (CMA.url) CMA.url.update({ form: FORM, recordId: null, isNew: false }, true);
            setTimeout(() => dialog.remove(), 250);   // after the closing animation
        });
        dialog.open();

        const answer = await post({ action: 'get', id: id });
        if (!answer.success) {
            root.replaceChildren(el('div', 'mail-window__error', 'De e-mail is niet te openen: ' + answer.error));
            return;
        }
        render(root, dialog, answer.message);
    }

    CMA.emailLog = { open: open, resend: resend };
    CMA.recordWindows = CMA.recordWindows || {};
    CMA.recordWindows[FORM] = open;
})();
