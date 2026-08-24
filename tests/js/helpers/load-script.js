import fs from 'node:fs';

export function loadScript(path) {
    window.eval(fs.readFileSync(path, 'utf8'));
}
