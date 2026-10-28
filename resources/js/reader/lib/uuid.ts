/**
 * UUID v4 for mutation ids. `crypto.randomUUID()` only exists in secure
 * contexts; testing on a phone over plain http on the LAN is not one.
 */
export function uuid(): string {
    if (typeof crypto.randomUUID === 'function' && globalThis.isSecureContext) {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0'));

    return `${hex.slice(0, 4).join('')}-${hex.slice(4, 6).join('')}-${hex.slice(6, 8).join('')}-${hex.slice(8, 10).join('')}-${hex.slice(10).join('')}`;
}
