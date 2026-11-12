const fs = require('fs');
const path = require('path');
const dir = path.join(__dirname, '..', 'resources', 'js', 'modules', 'posbot', 'reports', 'pages');
let n = 0;
for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.jsx'))) {
    const fp = path.join(dir, file);
    let src = fs.readFileSync(fp, 'utf8');
    src = src.replace(/^(\s*)return <DataTable(?! card=)/gm, (m, i) => { n++; return `${i}return <DataTable card={false}`; });
    fs.writeFileSync(fp, src);
}
console.log(`card={false} added to ${n} single-line tables`);
