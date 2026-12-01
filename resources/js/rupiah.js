/**
 * Indonesian price format helpers: "1.500.000" (dots group thousands),
 * "1.666,67" (comma before decimals). Same rules as
 * App\Http\Middleware\NormalizeRupiahInput on the server.
 */

const INDONESIAN_THOUSANDS = /^-?\d{1,3}(\.\d{3})+(,\d*)?$/;
const MACHINE_NUMBER = /^-?\d+(\.\d+)?$/;

function clean(value) {
    return String(value ?? '').replace(/^\s*Rp\.?\s*/i, '').replace(/\s+/g, '');
}

/**
 * Read a price typed or shown in either format. Returns NaN when empty or
 * not a number, so callers can keep their `|| 0` fallbacks.
 *   "1.500.000" -> 1500000, "1.666,67" -> 1666.67,
 *   "15000.00" (from the database) -> 15000, 1500 -> 1500
 */
export function parseRupiah(value) {
    if (typeof value === 'number') {
        return value;
    }

    const text = clean(value);
    if (text === '') {
        return NaN;
    }

    if (text.includes(',') || INDONESIAN_THOUSANDS.test(text)) {
        const normalized = text.replace(/\./g, '').replace(',', '.');
        return /^-?\d*(\.\d*)?$/.test(normalized) ? parseFloat(normalized) : NaN;
    }

    return MACHINE_NUMBER.test(text) ? parseFloat(text) : NaN;
}

function groupThousands(digits) {
    return digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

/**
 * Display a price: 1500000 -> "1.500.000", 1666.67 -> "1.666,67".
 *
 * With { typing: true } the text is what the user is typing, so every dot is
 * a thousand separator and a trailing comma / partial decimals are kept
 * ("1.500," stays while they type the cents).
 */
export function formatRupiah(value, { typing = false } = {}) {
    if (typing) {
        const text = clean(value);
        const commaAt = text.indexOf(',');
        const integerPart = (commaAt === -1 ? text : text.slice(0, commaAt)).replace(/\D/g, '');
        const decimalPart = commaAt === -1 ? null : text.slice(commaAt + 1).replace(/\D/g, '').slice(0, 2);

        if (integerPart === '' && decimalPart === null) {
            return '';
        }

        const integer = groupThousands(integerPart.replace(/^0+(?=\d)/, '') || '0');
        return decimalPart === null ? integer : `${integer},${decimalPart}`;
    }

    const number = parseRupiah(value);
    if (Number.isNaN(number)) {
        return String(value ?? '');
    }

    const rounded = Math.round(number * 100) / 100;
    const negative = rounded < 0 ? '-' : '';
    const [integer, decimals] = Math.abs(rounded).toFixed(2).split('.');

    return negative + groupThousands(integer) + (decimals === '00' ? '' : `,${decimals}`);
}

/**
 * What the form submits: "1.500.000" -> "1500000", "1.666,67" -> "1666.67".
 * Anything that is not a number is sent unchanged so server validation
 * reports it.
 */
export function rupiahToMachine(value) {
    const number = parseRupiah(value);
    if (Number.isNaN(number)) {
        return clean(value);
    }

    return String(Math.round(number * 100) / 100);
}
