#!/usr/bin/env node
const assert = require('node:assert/strict');
const fs = require('node:fs');
const readline = require('node:readline');

// A local protocol peer: validate the handshake and exercise real pipe framing/lifecycle.
assert.deepEqual(process.argv.slice(2), ['app-server']);
const scenario = JSON.parse(fs.readFileSync(__filename + '.json', 'utf8'));
fs.writeFileSync(__filename + '.requests', '');
let initialized = false;
let notified = false;
const lines = readline.createInterface({ input: process.stdin });
lines.on('line', line => {
    const message = JSON.parse(line);
    fs.appendFileSync(__filename + '.requests', line + '\n');
    if (message.method === 'initialize') {
        assert.equal(initialized, false);
        initialized = true;
        if (scenario.hang) return;
        if (scenario.earlyExit) process.exit(0);
        process.stdout.write(JSON.stringify(scenario.initializeError
            ? { id: message.id, error: { code: -1, message: 'Initialization failed' } }
            : { id: message.id, result: { userAgent: 'fixture' } }) + '\n');
    } else if (message.method === 'initialized') {
        assert.equal(initialized, true);
        notified = true;
    } else if (message.method === 'skills/list') {
        assert.equal(notified, true);
        assert.deepEqual(message.params, { cwds: [process.cwd()], forceReload: true });
        if (scenario.malformed) {
            process.stdout.write('invalid JSON\n');
            return;
        }
        const reply = scenario.rpcError
            ? { id: message.id, error: { code: -1, message: 'Skills failed' } }
            : { id: message.id, result: scenario.invalidSkills ? { data: [{}] } : {
                data: [{ cwd: process.cwd(), skills: scenario.skills ?? [], errors: scenario.errors ?? [] }]
            } };
        // Include an unsolicited notification and split a reply across separate writes.
        const output = JSON.stringify({ method: 'skills/changed' }) + '\n' + JSON.stringify(reply) + '\n';
        const middle = Math.floor(output.length / 2);
        process.stdout.write(output.slice(0, middle));
        setImmediate(() => process.stdout.write(output.slice(middle)));
    } else {
        throw new Error(`Unexpected method: ${message.method}`);
    }
});
