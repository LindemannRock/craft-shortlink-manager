import assert from 'node:assert/strict';
import {execFileSync, spawnSync} from 'node:child_process';
import {chmodSync, cpSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, realpathSync, rmSync, statSync, symlinkSync, writeFileSync} from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const packageRoot = path.resolve(import.meta.dirname, '../..');
const gatePath = path.join(packageRoot, 'scripts/quality-gate.mjs');
const expectedIds = [
    'php-diagnostics',
    'composer-validation',
    'platform-compatibility',
    'composer-audit',
    'php-quality',
    'asset-build-parity',
    'phpunit',
    'tooling-contracts',
];

function definitions() {
    return JSON.parse(execFileSync('node', [gatePath, '--list'], {cwd: packageRoot, encoding: 'utf8'}));
}

function probeFixture() {
    const root = mkdtempSync(path.join(os.tmpdir(), 'shortlink-manager-gate-'));
    const probePath = path.join(root, 'probe.sh');
    const logPath = path.join(root, 'constituents.log');
    writeFileSync(probePath, `#!/bin/sh\nprintf '%s:%s\n' "$1" "$2" >> "$SHORTLINK_MANAGER_GATE_PROBE_LOG"\nif [ "$1" = "$SHORTLINK_MANAGER_GATE_FAIL_ID" ]; then exit 71; fi\nexit 0\n`, {mode: 0o700});
    chmodSync(probePath, 0o700);

    return {
        run(failId = '') {
            return spawnSync('node', [gatePath, '--probe', probePath], {
                cwd: packageRoot,
                encoding: 'utf8',
                env: {
                    ...process.env,
                    SHORTLINK_MANAGER_GATE_PROBE_LOG: logPath,
                    SHORTLINK_MANAGER_GATE_FAIL_ID: failId,
                },
            });
        },
        ids() {
            try {
                return readFileSync(logPath, 'utf8').trim().split('\n').filter(Boolean).map((line) => line.split(':')[0]);
            } catch {
                return [];
            }
        },
        reset() {
            writeFileSync(logPath, '');
        },
        cleanup() {
            rmSync(root, {recursive: true, force: true});
        },
    };
}

function actFixture() {
    const root = mkdtempSync(path.join(os.tmpdir(), 'shortlink-manager-act-'));
    const binRoot = path.join(root, 'bin');
    const resources = path.join(root, 'owned-resources');
    const logPath = path.join(root, 'act.log');
    mkdirSync(path.join(root, '.github/workflows'), {recursive: true});
    mkdirSync(path.join(root, 'scripts'), {recursive: true});
    mkdirSync(binRoot, {recursive: true});
    mkdirSync(resources, {recursive: true});
    cpSync(path.join(packageRoot, 'scripts/act-quality-gates'), path.join(root, 'scripts/act-quality-gates'));
    cpSync(path.join(packageRoot, '.github/workflows/ci.yml'), path.join(root, '.github/workflows/ci.yml'));
    const actPath = path.join(binRoot, 'act');
    writeFileSync(actPath, `#!/bin/sh\nprintf '%s\n' "$*" > "$SHORTLINK_MANAGER_ACT_LOG"\ntouch "$SHORTLINK_MANAGER_ACT_RESOURCES/container" "$SHORTLINK_MANAGER_ACT_RESOURCES/network"\ncase " $* " in *" --rm "*) rm -f "$SHORTLINK_MANAGER_ACT_RESOURCES"/* ;; esac\nexit 73\n`, {mode: 0o700});
    chmodSync(actPath, 0o700);

    return {
        run: () => spawnSync('/bin/bash', ['scripts/act-quality-gates', '--verbose'], {
            cwd: root,
            encoding: 'utf8',
            env: {
                ...process.env,
                BASH_ENV: '',
                PATH: `${binRoot}:/usr/bin:/bin`,
                SHORTLINK_MANAGER_ACT_LOG: logPath,
                SHORTLINK_MANAGER_ACT_RESOURCES: resources,
            },
        }),
        log: () => readFileSync(logPath, 'utf8'),
        resources: () => readdirSync(resources),
        cleanup: () => rmSync(root, {recursive: true, force: true}),
    };
}

const workspaceCall = ['ddev', 'exec', 'cd plugins/shortlink-manager && composer ci'];
const platformCall = ['composer', 'check-platform-reqs', '--no-interaction'];
const toolCheckCall = ['php', 'scripts/check-quality-platform.php'];
const packageChecksCall = ['composer', 'ci'];

function hookFixture({packagePath = 'plugins/shortlink-manager', workspaceMarker = true} = {}) {
    const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), 'shortlink-manager-hook-')));
    const fixturePackageRoot = path.join(root, packagePath);
    const hookPath = path.join(fixturePackageRoot, '.githooks/pre-commit');
    const callLog = path.join(root, 'calls.log');
    const temporaryRoot = path.join(root, 'tmp');
    const sourceHookPath = path.join(packageRoot, '.githooks/pre-commit');
    const protectedPaths = [hookPath, ...['tracked.txt', 'staged-equivalent.txt'].map((name) => path.join(fixturePackageRoot, name))];
    const mockedExecutables = ['ddev', 'php', 'composer', 'phpstan', 'ecs', 'phpunit', 'node', 'npm', 'act', 'git'];

    mkdirSync(path.dirname(hookPath), {recursive: true});
    mkdirSync(temporaryRoot);
    cpSync(sourceHookPath, hookPath);
    chmodSync(hookPath, statSync(sourceHookPath).mode & 0o777);
    for (const filePath of protectedPaths.slice(1)) {
        writeFileSync(filePath, `${path.basename(filePath)} bytes\n`);
    }
    if (workspaceMarker) {
        mkdirSync(path.join(root, '.ddev'));
        writeFileSync(path.join(root, '.ddev/config.yaml'), 'name: hook-fixture\n');
    }

    const mockPath = path.join(root, 'mock-command');
    writeFileSync(mockPath, `#!/bin/sh
command_name="\${0##*/}"
{
    printf '%s\\t%s' "$PWD" "$command_name"
    printf '\\t%s' "$@"
    printf '\\n'
} >> "$SHORTLINK_MANAGER_HOOK_CALL_LOG"
if [ "$command_name $*" = "$SHORTLINK_MANAGER_HOOK_FAIL_CALL" ]; then
    exit "$SHORTLINK_MANAGER_HOOK_FAIL_STATUS"
fi
exit 0
`, {mode: 0o700});
    chmodSync(mockPath, 0o700);

    // Each PATH holds only mocks and dirname, so no real tool is reachable.
    const createBin = (missing) => {
        const binRoot = path.join(root, `bin-without-${missing || 'nothing'}`);
        mkdirSync(binRoot);
        symlinkSync('/usr/bin/dirname', path.join(binRoot, 'dirname'));
        for (const executable of mockedExecutables.filter((name) => name !== missing)) {
            symlinkSync(mockPath, path.join(binRoot, executable));
        }
        return binRoot;
    };
    const bins = Object.fromEntries(['', 'ddev', 'php', 'composer'].map((missing) => [missing, createBin(missing)]));

    const snapshot = () => ({
        entries: readdirSync(root, {recursive: true}).sort(),
        bytes: protectedPaths.map((filePath) => readFileSync(filePath, 'utf8')),
        modes: protectedPaths.map((filePath) => statSync(filePath).mode),
    });

    return {
        // Runs the hook, proves it left the fixture untouched, and returns its ordered calls.
        run({failCall = [], failStatus = 0, missing = ''} = {}) {
            writeFileSync(callLog, '');
            const before = snapshot();
            const result = spawnSync(hookPath, [], {
                cwd: fixturePackageRoot,
                encoding: 'utf8',
                env: {
                    BASH_ENV: '',
                    PATH: bins[missing],
                    TMPDIR: temporaryRoot,
                    SHORTLINK_MANAGER_HOOK_CALL_LOG: callLog,
                    SHORTLINK_MANAGER_HOOK_FAIL_CALL: failCall.join(' '),
                    SHORTLINK_MANAGER_HOOK_FAIL_STATUS: String(failStatus),
                },
            });
            assert.deepEqual(snapshot(), before);
            const calls = readFileSync(callLog, 'utf8').split('\n').filter(Boolean).map((line) => line.split('\t'));
            for (const [cwd] of calls) {
                assert.equal(cwd, fixturePackageRoot);
            }
            return {status: result.status, stderr: result.stderr, calls: calls.map(([, ...call]) => call)};
        },
        cleanup() {
            rmSync(root, {recursive: true, force: true});
        },
    };
}

function toolCheckFixture({installed = true} = {}) {
    const root = mkdtempSync(path.join(os.tmpdir(), 'shortlink-manager-tool-check-'));
    const fixturePackageRoot = path.join(root, 'clone');
    const temporaryRoot = path.join(root, 'tmp');
    const recordPath = path.join(root, 'analysis.json');
    const statusPath = path.join(root, 'analysis-status');
    const phpString = (value) => `'${value.replace(/[\\']/g, '\\$&')}'`;
    mkdirSync(path.join(fixturePackageRoot, 'scripts'), {recursive: true});
    mkdirSync(temporaryRoot);
    cpSync(
        path.join(packageRoot, 'scripts/check-quality-platform.php'),
        path.join(fixturePackageRoot, 'scripts/check-quality-platform.php'),
    );
    if (installed) {
        mkdirSync(path.join(fixturePackageRoot, 'vendor/bin'), {recursive: true});
        writeFileSync(path.join(fixturePackageRoot, 'vendor/autoload.php'), '<?php\n');
        writeFileSync(path.join(fixturePackageRoot, 'vendor/bin/phpstan'), `<?php
$probe = $argv[array_key_last($argv)];
file_put_contents(${phpString(recordPath)}, json_encode([
    'arguments' => array_slice($argv, 1, -1),
    'probe' => $probe,
    'source' => file_get_contents($probe),
]));
fwrite(STDOUT, "analysis output\\n");
fwrite(STDERR, "analysis diagnostics\\n");
exit((int)file_get_contents(${phpString(statusPath)}));
`);
    }
    const entries = () => readdirSync(fixturePackageRoot, {recursive: true}).sort();

    return {
        run(status = 0) {
            writeFileSync(statusPath, String(status));
            const before = entries();
            const result = spawnSync('php', ['scripts/check-quality-platform.php'], {
                cwd: fixturePackageRoot,
                encoding: 'utf8',
                env: {...process.env, TMPDIR: temporaryRoot},
            });
            assert.deepEqual(entries(), before);
            return result;
        },
        analysis: () => JSON.parse(readFileSync(recordPath, 'utf8')),
        temporaryRoot,
        temporaryFiles: () => readdirSync(temporaryRoot),
        cleanup: () => rmSync(root, {recursive: true, force: true}),
    };
}

test('aggregate declares each ShortLink constituent exactly once', () => {
    const declared = definitions();
    assert.deepEqual(declared.map(({id}) => id), expectedIds);
    assert.equal(new Set(declared.map(({id}) => id)).size, expectedIds.length);
    assert.equal(new Set(declared.map(({family}) => family)).size, expectedIds.length);
    assert.match(
        declared.find(({id}) => id === 'composer-validation').standalone,
        /^composer --no-plugins validate /,
    );
    assert.doesNotMatch(JSON.stringify(declared), /test-craft-compat|smoke-test|php.?8\.2|php.?8\.4|php.?8\.5|act-quality-gates/i);
});

test('canonical Composer quality gate has one orchestrator and timeout owner', () => {
    const composer = JSON.parse(readFileSync(path.join(packageRoot, 'composer.json'), 'utf8'));
    assert.deepEqual(composer.scripts['quality-gate'], [
        'Composer\\Config::disableProcessTimeout',
        'node scripts/quality-gate.mjs',
    ]);
});

test('Composer test aliases keep complete suites disposable and direct PHPUnit diagnostic-only', () => {
    const composer = JSON.parse(readFileSync(path.join(packageRoot, 'composer.json'), 'utf8'));
    const disposableCommand = 'php tests/Fixtures/Project/run.php --no-progress';

    assert.equal(composer.scripts.test, disposableCommand);
    assert.equal(composer.scripts['test:direct'], 'phpunit --colors=always');
    assert.deepEqual(composer.scripts['ci:full'], ['@ci', '@test']);
    assert.equal(definitions().find(({id}) => id === 'phpunit').standalone, disposableCommand);
});

test('PHP quality tooling declares its executable and includes product, tests, bootstrap support, and ECS config', () => {
    const composer = JSON.parse(readFileSync(path.join(packageRoot, 'composer.json'), 'utf8'));
    const phpstan = readFileSync(path.join(packageRoot, 'phpstan.neon'), 'utf8');
    const ecs = readFileSync(path.join(packageRoot, 'ecs.php'), 'utf8');
    assert.equal(composer['require-dev']['phpstan/phpstan'], '^1.12.33');
    assert.match(phpstan, /paths:\s*\n\s*- src\s*\n\s*- tests/);
    assert.match(phpstan, /scanFiles:\s*\n\s*- tests\/Stubs\/BaseTestingBootstrap\.php/);
    assert.match(ecs, /__DIR__ \. '\/src'[\s\S]*__DIR__ \. '\/tests'[\s\S]*__FILE__/);
});

test('package dependency floors match the validated release contracts', () => {
    const composer = JSON.parse(readFileSync(path.join(packageRoot, 'composer.json'), 'utf8'));
    assert.equal(composer.require['craftcms/cms'], '^5.12.7');
    assert.equal(composer.require['lindemannrock/craft-plugin-base'], '^5.43.0');
    assert.equal(composer.require['lindemannrock/craft-logging-library'], '^5.21.3');
    assert.equal(composer['require-dev']['lindemannrock/craft-redirect-manager'], '^5.43.0');
});

test('PHPUnit bootstrap supports package and workspace dependency layouts', () => {
    const bootstrap = readFileSync(path.join(packageRoot, 'tests/bootstrap.php'), 'utf8');
    const packageVendor = "dirname(__DIR__) . '/vendor/lindemannrock/craft-plugin-base/src/testing/bootstrap.php'";
    const workspaceVendor = "dirname(__DIR__, 3) . '/vendor/lindemannrock/craft-plugin-base/src/testing/bootstrap.php'";
    assert.ok(bootstrap.indexOf(packageVendor) < bootstrap.indexOf(workspaceVendor));
    assert.match(bootstrap, /craft-plugin-base \^5\.43\.0/);
});

test('PHPUnit constituent owns a disposable MySQL Craft project', () => {
    const declared = definitions().find(({id}) => id === 'phpunit');
    const projectRunner = readFileSync(path.join(packageRoot, 'tests/Support/DisposableCraftProject.php'), 'utf8');
    const testCase = readFileSync(path.join(packageRoot, 'tests/TestCase.php'), 'utf8');
    assert.equal(declared.standalone, 'php tests/Fixtures/Project/run.php --no-progress');
    assert.match(declared.workspace, /SHORTLINK_MANAGER_FIXTURE_SOURCE_VENDOR_ROOT=\/var\/www\/html\/vendor/);
    assert.match(projectRunner, /assertNoPluginTestResidue\(\)/);
    assert.match(projectRunner, /'shortlinkmanager'[\s\S]*'shortlinkmanager_content'[\s\S]*'shortlinkmanager_analytics'/);
    assert.match(testCase, /finally\s*\{[\s\S]*parent::tearDown\(\);[\s\S]*finally\s*\{[\s\S]*purgeTestShortLinks\(\)/);
    assert.match(testCase, /trackShortLinkForCleanup\(ShortLink \$element\)/);

    const ci = readFileSync(path.join(packageRoot, '.github/workflows/ci.yml'), 'utf8');
    assert.match(ci, /^    container: node:24-bookworm$/m);
    assert.doesNotMatch(ci, /^        ports:/m);
    assert.match(ci, /services:\s*\n\s*db:\s*\n\s*image: mysql:8\.4/);
    assert.match(ci, /SHORTLINK_MANAGER_FIXTURE_DB_HOST: db$/m);
});

test('aggregate preserves order and propagates every constituent failure', async (context) => {
    const current = probeFixture();
    try {
        assert.equal(current.run().status, 0);
        assert.deepEqual(current.ids(), expectedIds);
        for (const id of expectedIds) {
            await context.test(id, () => {
                current.reset();
                const result = current.run(id);
                assert.equal(result.status, 71, `${id}\n${result.stdout}\n${result.stderr}`);
                assert.equal(current.ids().at(-1), id);
            });
        }
    } finally {
        current.cleanup();
    }
});

test('CI invokes only the canonical package authority after exact trust and dependency setup', () => {
    const ci = readFileSync(path.join(packageRoot, '.github/workflows/ci.yml'), 'utf8');
    assert.equal((ci.match(/run:\s+composer quality-gate/g) ?? []).length, 1);
    assert.doesNotMatch(ci, /run:\s+composer\s+(?:audit|phpstan|check-cs|ci(?::full)?|test)\b/);
    assert.match(ci, /npm ci --prefix src\/web\/assets --ignore-scripts/);
    assert.equal((ci.match(/safe\.directory/g) ?? []).length, 1);
    assert.match(ci, /safe\.directory "\$GITHUB_WORKSPACE"/);
    assert.doesNotMatch(ci, /safe\.directory[^\n]*\*/);
    assert.ok(ci.indexOf('actions/checkout@v6') < ci.indexOf('safe.directory'));
    assert.ok(ci.indexOf('safe.directory') < ci.indexOf('composer quality-gate'));
});

test('Act targets the authoritative CI job, forwards arguments, propagates failure, and requests cleanup', () => {
    const current = actFixture();
    try {
        const result = current.run();
        assert.equal(result.status, 73, result.stderr);
        assert.match(current.log(), /-W \.github\/workflows\/ci\.yml/);
        assert.match(current.log(), /-j quality-gates/);
        assert.match(current.log(), /--container-architecture linux\/amd64/);
        assert.match(current.log(), /--rm/);
        assert.match(current.log(), /--verbose/);
        assert.deepEqual(current.resources(), []);
    } finally {
        current.cleanup();
    }
});

test('pre-commit is executable, valid Bash, and never names a mutating or heavyweight command', () => {
    const hookPath = path.join(packageRoot, '.githooks/pre-commit');
    assert.notEqual(statSync(hookPath).mode & 0o111, 0);
    assert.equal(spawnSync('/bin/bash', ['-n', hookPath]).status, 0);
    assert.doesNotMatch(
        readFileSync(hookPath, 'utf8'),
        /vendor\/bin|phpstan|ecs|--fix|\bgit\b|phpunit|quality-gate|ci:full|act-quality-gates|node|npm|mktemp|trap/i,
    );
});

test('workspace pre-commit runs only the DDEV checks and returns their exact status', () => {
    const current = hookFixture();
    try {
        for (const status of [0, 73]) {
            const result = current.run({failCall: workspaceCall, failStatus: status});
            assert.equal(result.status, status, result.stderr);
            assert.deepEqual(result.calls, [workspaceCall]);
        }
    } finally {
        current.cleanup();
    }
});

test('workspace pre-commit without DDEV fails without falling back to host tools', () => {
    const current = hookFixture();
    try {
        const result = current.run({missing: 'ddev'});
        assert.equal(result.status, 127);
        assert.match(result.stderr, /pre-commit requires DDEV/);
        assert.match(result.stderr, /ddev exec "cd plugins\/shortlink-manager && composer ci"/);
        assert.deepEqual(result.calls, []);
    } finally {
        current.cleanup();
    }
});

test('standalone pre-commit checks its own clone in order without calling DDEV', async (context) => {
    for (const [name, options] of [
        ['clone outside a workspace', {packagePath: 'shortlink-clone', workspaceMarker: false}],
        ['matching directory names without a DDEV project', {workspaceMarker: false}],
        ['second checkout inside the DDEV project', {packagePath: 'plugins/shortlink-manager-copy'}],
    ]) {
        await context.test(name, () => {
            const current = hookFixture(options);
            try {
                const result = current.run();
                assert.equal(result.status, 0, result.stderr);
                assert.deepEqual(result.calls, [platformCall, toolCheckCall, packageChecksCall]);
            } finally {
                current.cleanup();
            }
        });
    }
});

test('standalone pre-commit stops at the first failing check and returns its status', async (context) => {
    const current = hookFixture({packagePath: 'shortlink-clone', workspaceMarker: false});
    const sequence = [platformCall, toolCheckCall, packageChecksCall];
    try {
        for (const [index, failCall] of sequence.entries()) {
            await context.test(failCall.join(' '), () => {
                const result = current.run({failCall, failStatus: 41 + index});
                assert.equal(result.status, 41 + index, result.stderr);
                assert.deepEqual(result.calls, sequence.slice(0, index + 1));
                assert.match(result.stderr, new RegExp(`\\(exit ${41 + index}\\)`));
            });
        }
    } finally {
        current.cleanup();
    }
});

test('standalone pre-commit requires PHP and Composer before running any check', async (context) => {
    const current = hookFixture({packagePath: 'shortlink-clone', workspaceMarker: false});
    try {
        for (const [missing, label] of [['php', 'PHP'], ['composer', 'Composer']]) {
            await context.test(label, () => {
                const result = current.run({missing});
                assert.equal(result.status, 127);
                assert.match(result.stderr, new RegExp(`requires ${label}\\b`));
                assert.deepEqual(result.calls, []);
            });
        }
    } finally {
        current.cleanup();
    }
});

test('quality-tool check returns the analysis status and removes its temporary probe', async (context) => {
    const current = toolCheckFixture();
    try {
        for (const status of [0, 43]) {
            await context.test(status === 0 ? 'accepted' : 'rejected', () => {
                const result = current.run(status);
                assert.equal(result.status, status, `${result.stdout}\n${result.stderr}`);
                const {arguments: analysisArguments, probe, source} = current.analysis();
                assert.equal(analysisArguments[0], 'analyse');
                assert.equal(path.dirname(probe), current.temporaryRoot);
                assert.match(path.basename(probe), /^shortlink-manager-quality-platform-[0-9a-f]{16}\.php$/);
                assert.equal((source.match(/#\[CoversClass\(/g) ?? []).length, 2);
                assert.deepEqual(current.temporaryFiles(), []);
                if (status !== 0) {
                    assert.match(result.stderr, /analysis output/);
                    assert.match(result.stderr, /analysis diagnostics/);
                }
            });
        }
    } finally {
        current.cleanup();
    }
});

test('quality-tool check fails clearly when dependencies are not installed', () => {
    const current = toolCheckFixture({installed: false});
    try {
        const result = current.run();
        assert.equal(result.status, 2);
        assert.match(result.stderr, /Run composer install/);
        assert.deepEqual(current.temporaryFiles(), []);
    } finally {
        current.cleanup();
    }
});
