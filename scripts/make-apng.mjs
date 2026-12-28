// Assembles a directory of same-size PNG frames into an APNG.
// Usage: node scripts/make-apng.mjs <framesDir> <outFile> [fps]
import { readFileSync, writeFileSync, readdirSync } from 'node:fs';
import path from 'node:path';

const dir = process.argv[2];
const out = process.argv[3];
const fps = Number(process.argv[4] || 15);

const crcTable = (() => {
    const t = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
        let c = n;
        for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
        t[n] = c >>> 0;
    }
    return t;
})();
const crc32 = (buf) => {
    let c = 0xffffffff;
    for (const b of buf) c = crcTable[(c ^ b) & 0xff] ^ (c >>> 8);
    return (c ^ 0xffffffff) >>> 0;
};
const chunk = (type, data) => {
    const len = Buffer.alloc(4);
    len.writeUInt32BE(data.length);
    const td = Buffer.concat([Buffer.from(type, 'ascii'), data]);
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(td));
    return Buffer.concat([len, td, crc]);
};
const PNG_SIG = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
const chunksOf = (buf, type) => {
    const out = [];
    let o = 8;
    while (o < buf.length) {
        const len = buf.readUInt32BE(o);
        if (!type || buf.subarray(o + 4, o + 8).toString('ascii') === type) out.push(buf.subarray(o, o + 12 + len));
        o += 12 + len;
    }
    return out;
};

const files = readdirSync(dir).filter((f) => f.endsWith('.png')).sort();
if (!files.length) throw new Error('no frames');

const first = readFileSync(path.join(dir, files[0]));
const ihdr = chunksOf(first, 'IHDR')[0].subarray(8); // data only
const width = ihdr.readUInt32BE(0);
const height = ihdr.readUInt32BE(4);

let seq = 0;
const fcTL = () => {
    const b = Buffer.alloc(26);
    b.writeUInt32BE(seq++, 0);
    b.writeUInt32BE(width, 4);
    b.writeUInt32BE(height, 8);
    b.writeUInt32BE(0, 12); // x
    b.writeUInt32BE(0, 16); // y
    b.writeUInt16BE(1, 20); // delay_num
    b.writeUInt16BE(fps, 22); // delay_den
    b.writeUInt8(0, 24); // dispose_op = none
    b.writeUInt8(0, 25); // blend_op = source
    return b;
};

const parts = [PNG_SIG];
parts.push(chunk('IHDR', ihdr));
const actl = Buffer.alloc(8);
actl.writeUInt32BE(files.length, 0);
actl.writeUInt32BE(0, 4); // loop forever
parts.push(chunk('acTL', actl));

for (const [i, f] of files.entries()) {
    const buf = i === 0 ? first : readFileSync(path.join(dir, f));
    parts.push(chunk('fcTL', fcTL()));
    for (const idat of chunksOf(buf, 'IDAT')) {
        const payload = idat.subarray(8, 8 + idat.readUInt32BE(0));
        if (i === 0) {
            parts.push(chunk('IDAT', payload));
        } else {
            const fdat = Buffer.alloc(4);
            fdat.writeUInt32BE(seq++, 0);
            parts.push(chunk('fdAT', Buffer.concat([fdat, payload])));
        }
    }
}
parts.push(chunk('IEND', Buffer.alloc(0)));
writeFileSync(out, Buffer.concat(parts));
console.log(`${out}: ${files.length} frames, ${(readFileSync(out).length / 1048576).toFixed(1)} MB`);
