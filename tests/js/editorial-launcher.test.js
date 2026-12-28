import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { expect, it } from 'vitest';

it('keeps project and database overrides out of every editorial subprocess', () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mi-launcher-'));
    try {
        for (const dir of ['tests/pilot', 'tests/ci', 'vendor/craftcms', 'node_modules/playwright']) {
            fs.mkdirSync(path.join(root, dir), { recursive: true });
        }
        const launcher = 'tests/pilot/start-editorial.sh';
        fs.copyFileSync(launcher, path.join(root, launcher));
        fs.writeFileSync(path.join(root, 'vendor/craftcms/plugins.php'), '');
        // Stub every external step, including the exit trap. Never start a real server here.
        const stub = (name, script) => fs.writeFileSync(path.join(root, name), '#!/bin/bash\n' + script, { mode: 0o700 });
        stub('mktemp', 'pwd');
        for (const tool of ['initdb', 'pg_ctl', 'createdb', 'php', 'tests/ci/setup-craft.sh', 'node']) {
            stub(tool, 'echo "${0##*/} $MITEST_DB_SERVER" >> calls\nenv | grep -q mi-foreign-project && exit 43\nexit 0');
        }
        execFileSync('bash', [launcher, '--rehearse'], {
            cwd: root,
            env: {
                PATH: root + ':' + process.env.PATH,
                HOME: root,
                CRAFT_DOTENV_PATH: 'mi-foreign-project',
                CRAFT_CONFIG_PATH: 'mi-foreign-project',
                CRAFT_DB_DATABASE: 'mi-foreign-project',
                PGHOSTADDR: 'mi-foreign-project',
                PGSERVICE: 'mi-foreign-project',
            },
        });
        const physicalRoot = fs.realpathSync(root);
        const calls = fs.readFileSync(path.join(root, 'calls'), 'utf8').trim().split('\n');
        expect(calls).toEqual(['initdb', 'pg_ctl', 'createdb', 'setup-craft.sh', 'node', 'pg_ctl']
            .map(name => name + ' ' + physicalRoot));
    } finally {
        fs.rmSync(root, { recursive: true, force: true });
    }
});
