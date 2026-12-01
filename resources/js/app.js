import './bootstrap';

import Alpine from 'alpinejs';
import TomSelect from "tom-select";
import "tom-select/dist/css/tom-select.css";
import { formatRupiah, parseRupiah, rupiahToMachine } from './rupiah';


window.Alpine = Alpine;
window.TomSelect = TomSelect;
window.formatRupiah = formatRupiah;
window.parseRupiah = parseRupiah;

/*
 * Mouse wheel over a focused <input type="number"> silently changes its
 * value (browser default). Blur it instead, once for the whole app, so the
 * page scrolls and the number stays as typed.
 */
document.addEventListener('wheel', (event) => {
    const input = event.target;

    if (input instanceof HTMLInputElement && input.type === 'number' && input === document.activeElement) {
        input.blur();
    }
}, { passive: true });

/*
 * x-rupiah: price field shown with Indonesian thousand separators
 * (1.500.000, decimals after a comma). The form still submits a plain
 * number (1500000 / 1666.67) — see the formdata listener below.
 */
Alpine.directive('rupiah', (el) => {
    const reformat = (event) => {
        const before = el.value;
        const caret = el.selectionStart ?? before.length;
        const pasted = event?.inputType === 'insertFromPaste' || event?.inputType === 'insertFromDrop';
        const significantBeforeCaret = before.slice(0, caret).replace(/[^\d,]/g, '').length;

        // Pasted text may be a plain number ("1500000.00"); typed text is Indonesian.
        const formatted = pasted ? formatRupiah(before) : formatRupiah(before, { typing: true });
        if (formatted === before) {
            return;
        }
        el.value = formatted;

        if (document.activeElement === el) {
            let position = 0;
            let seen = 0;
            while (position < formatted.length && seen < significantBeforeCaret) {
                if (/[\d,]/.test(formatted[position])) {
                    seen++;
                }
                position++;
            }
            el.setSelectionRange(position, position);
        }
    };

    if (el.value !== '') {
        el.value = formatRupiah(el.value);
    }
    el.addEventListener('input', reformat);

    const form = el.form;
    if (form && ! form.dataset.rupiahFormdata) {
        form.dataset.rupiahFormdata = '1';
        form.addEventListener('formdata', (event) => {
            const byName = new Map();
            form.querySelectorAll('[x-rupiah][name]').forEach((input) => {
                if (input.disabled) {
                    return;
                }
                if (! byName.has(input.name)) {
                    byName.set(input.name, []);
                }
                byName.get(input.name).push(rupiahToMachine(input.value));
            });

            byName.forEach((values, name) => {
                event.formData.delete(name);
                values.forEach((value) => event.formData.append(name, value));
            });
        });
    }
});

Alpine.start();
