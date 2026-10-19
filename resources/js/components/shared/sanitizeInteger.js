/**
 * Sanitize a string to only allow whole numbers (non-negative integers).
 * Strips letters, decimals, and any non-digit characters.
 *
 * @param {string} value - The raw input value
 * @returns {string} - A string containing only digits, or empty string
 */
export function sanitizeInteger(value) {
    if (value === null || value === undefined) return '';
    // Remove everything that is not a digit
    return String(value).replace(/[^0-9]/g, '');
}

/**
 * onKeyDown handler that blocks decimal points, minus signs, and exponent notation (e/E)
 * so the user cannot type them into a number field.
 *
 * @param {KeyboardEvent} e
 */
export function blockNonIntegerKeys(e) {
    const blocked = ['.', '-', '+', 'e', 'E', ','];
    if (blocked.includes(e.key)) {
        e.preventDefault();
    }
}

/**
 * Props to spread onto any <input> that should only accept whole-number quantities.
 * Usage: <input type="number" min="0" step="1" {...integerInputProps} onChange={(e) => set(sanitizeInteger(e.target.value))} />
 */
export const integerInputProps = {
    min: '0',
    step: '1',
    onKeyDown: blockNonIntegerKeys,
};
