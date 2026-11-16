import assert from 'node:assert/strict';
import { mkdtemp, mkdir, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';

const verifier = fileURLToPath(new URL('../verify-contract.mjs', import.meta.url));

function operation(operationId) {
  return { operationId, responses: { '200': { description: 'OK' } } };
}

function contract() {
  return {
    openapi: '3.2.0',
    info: { title: 'Contract verifier fixture', version: '1.0.0' },
    paths: { '/health': { get: operation('getHealth') } },
  };
}

function querystring() {
  return {
    name: 'filter',
    in: 'querystring',
    content: {
      'application/x-www-form-urlencoded': {
        schema: { type: 'object', properties: { name: { type: 'string' } } },
      },
    },
  };
}

function sharedCallbackContract() {
  const document = contract();
  document.components = {
    callbacks: {
      notify: { '{$request.query.callbackUrl}': { post: operation('notify') } },
      alias: { $ref: '#/components/callbacks/notify' },
    },
  };
  for (const method of ['post', 'put']) {
    document.paths['/health'][method] = {
      ...operation(`${method}Health`),
      parameters: [{ name: 'callbackUrl', in: 'query', schema: { type: 'string' } }],
      callbacks: {
        notify: { $ref: `#/components/callbacks/${method === 'post' ? 'notify' : 'alias'}` },
      },
    };
  }
  return document;
}

async function runFixture(t, document, { mode = 'update', root, files = {} } = {}) {
  const projectRoot = await mkdtemp(path.join(os.tmpdir(), 'openapi-verifier-test-'));
  t.after(() => rm(projectRoot, { recursive: true, force: true }));
  const gates = ['Redocly config', 'Redocly lint', 'JSON bundle'];
  if (mode === 'update') gates.push('Semantic comparison');
  // These tables are verifier inputs, not evidence that external tools ran.
  const fixtureFiles = {
    'openapi/openapi.yaml': root ?? JSON.stringify(document),
    'bundle.json': JSON.stringify(document),
    'redocly.yaml': 'apis:\n  api@v1:\n    root: openapi/openapi.yaml\n',
    'coverage.md': [
      '| Requirement | Source | Target | Status | Reason |',
      '| --- | --- | --- | --- | --- |',
      '| REQ-1 | synthetic fixture | #/openapi | represented | — |',
      '',
    ].join('\n'),
    'verification.md': [
      'Synthetic verification report for CLI regression tests.',
      '',
      '| Gate | Command | Exit status | Result | Evidence |',
      '| --- | --- | --- | --- | --- |',
      ...gates.map((gate) => `| ${gate} | fixture command | 0 | passed | fixture evidence |`),
      '',
    ].join('\n'),
    ...files,
  };
  for (const [relative, contents] of Object.entries(fixtureFiles)) {
    const target = path.join(projectRoot, relative);
    await mkdir(path.dirname(target), { recursive: true });
    await writeFile(target, contents);
  }
  const result = spawnSync(process.execPath, [
    verifier, '--mode', mode, '--project-root', projectRoot,
    '--root', 'openapi/openapi.yaml', '--bundle', 'bundle.json',
    '--coverage', 'coverage.md', '--verification', 'verification.md', '--format', 'json',
  ], { encoding: 'utf8', timeout: 10_000 });
  assert.ifError(result.error);
  assert.equal(result.stderr, '');
  return { exit: result.status, ...JSON.parse(result.stdout) };
}

function expectPassed(result) {
  assert.equal(result.exit, 0, JSON.stringify(result.checks.filter((check) => check.status === 'failed')));
  assert.equal(result.ok, true);
}

function expectFailed(result, id) {
  assert.equal(result.exit, 1);
  assert.equal(result.checks.find((check) => check.id === id)?.status, 'failed');
}

test('accepts a valid update through the public CLI', async (t) => {
  expectPassed(await runFixture(t, contract()));
});

for (const [field, value] of [['schema', {}], ['style', 'form'], ['explode', false], ['allowReserved', false]]) {
  test(`rejects querystring with top-level ${field}`, async (t) => {
    const document = contract();
    document.paths['/health'].get.parameters = [{ ...querystring(), [field]: value }];
    expectFailed(await runFixture(t, document), 'parameters.querystring');
  });
}

test('checks forbidden fields on inherited and referenced querystring parameters', async (t) => {
  const document = contract();
  document.components = { parameters: { filter: { ...querystring(), style: 'form' } } };
  document.paths['/health'].parameters = [{ $ref: '#/components/parameters/filter' }];
  expectFailed(await runFixture(t, document), 'parameters.querystring');
});

test('allows serialization fields in the querystring media type encoding', async (t) => {
  const document = contract();
  const parameter = querystring();
  parameter.content['application/x-www-form-urlencoded'].encoding = {
    name: { style: 'form', explode: true, allowReserved: false },
  };
  document.paths['/health'].get.parameters = [parameter];
  expectPassed(await runFixture(t, document));
});

test('requires name even when a querystring uses content', async (t) => {
  const document = contract();
  const parameter = querystring();
  delete parameter.name;
  document.paths['/health'].get.parameters = [parameter];
  expectFailed(await runFixture(t, document), 'parameters.querystring');
});

test('accepts a callback reused through direct and chained references', async (t) => {
  expectPassed(await runFixture(t, sharedCallbackContract()));
});

test('rejects duplicate IDs belonging to distinct callbacks', async (t) => {
  const document = sharedCallbackContract();
  document.components.callbacks.other = structuredClone(document.components.callbacks.notify);
  document.paths['/health'].put.callbacks.notify.$ref = '#/components/callbacks/other';
  expectFailed(await runFixture(t, document), 'operations.operation-id');
});

test('checks path parameters at every use of a shared Path Item', async (t) => {
  const document = contract();
  document.components = { pathItems: { shared: {
    parameters: [{ in: 'path', name: 'id', required: true, schema: { type: 'string' } }],
    get: operation('getItem'),
  } } };
  document.paths = {
    '/items/{id}': { $ref: '#/components/pathItems/shared' },
    '/other/{otherId}': { $ref: '#/components/pathItems/shared' },
  };
  const result = await runFixture(t, document);
  expectFailed(result, 'paths.parameters');
  assert.equal(result.checks.find((check) => check.id === 'operations.operation-id').status, 'passed');
});

for (const name of ['event', 'x-event', 'X-event']) {
  test(`checks operation IDs in webhook ${name}`, async (t) => {
    const document = contract();
    document.webhooks = { [name]: { post: operation('getHealth') } };
    expectFailed(await runFixture(t, document), 'operations.operation-id');
  });
}

test('accepts a valid x-prefixed webhook', async (t) => {
  const document = contract();
  document.webhooks = { 'x-event': { post: operation('receiveEvent') } };
  expectPassed(await runFixture(t, document));
});

test('checks references inside x-prefixed webhooks', async (t) => {
  const document = contract();
  document.webhooks = { 'x-event': { post: {
    ...operation('receiveEvent'),
    requestBody: { content: { 'application/json': { schema: { $ref: '#/components/schemas/Missing' } } } },
  } } };
  expectFailed(await runFixture(t, document), 'refs.internal');
});

test('checks querystring parameters inside x-prefixed webhooks', async (t) => {
  const document = contract();
  document.webhooks = { 'x-event': { post: {
    ...operation('receiveEvent'),
    parameters: [{ ...querystring(), allowReserved: true }],
  } } };
  expectFailed(await runFixture(t, document), 'parameters.querystring');
});

for (const responses of [{}, { 'x-note': {} }, { invalid: {} }, { '600': {} }, { '2xx': {} }]) {
  test(`rejects responses without a response key: ${JSON.stringify(responses)}`, async (t) => {
    const document = contract();
    document.paths['/health'].get.responses = responses;
    expectFailed(await runFixture(t, document), 'operations.responses');
  });
}

for (const status of ['100', '200', '599', '2XX', 'default']) {
  test(`accepts response key ${status}`, async (t) => {
    const document = contract();
    document.paths['/health'].get.responses = { [status]: {} };
    expectPassed(await runFixture(t, document));
  });
}

test('does not interpret response extensions as Response Objects', async (t) => {
  const document = contract();
  document.paths['/health'].get.responses['x-debug'] = {
    content: { 'application/json': { schema: { $ref: '#/not-an-oas-reference' } } },
  };
  expectPassed(await runFixture(t, document));
});

for (const key of ['openapi', '"openapi"', "'openapi'"]) {
  test(`reads YAML version from ${key}`, async (t) => {
    expectPassed(await runFixture(t, contract(), {
      root: `${key}: '3.2.0' # version\ninfo: {title: Fixture, version: '1.0.0'}\npaths: {}\n`,
    }));
  });
}

test('rejects duplicate version declarations with differently quoted keys', async (t) => {
  const result = await runFixture(t, contract(), {
    root: 'openapi: 3.2.0\n"openapi": 3.2.0\npaths: {}\n',
  });
  expectFailed(result, 'oas.version');
});

for (const pathKey of ['/', '"/"', "'/'"]) {
  test(`accepts Starter root path ${pathKey}`, async (t) => {
    const document = contract();
    document.paths = { '/': { get: operation('getRoot') } };
    expectPassed(await runFixture(t, document, {
      mode: 'new',
      root: `openapi: 3.2.0\ninfo: {title: Fixture, version: '1.0.0'}\npaths:\n  ${pathKey}:\n    $ref: paths/root.yaml\n`,
      files: { 'openapi/paths/root.yaml': JSON.stringify(document.paths['/']) },
    }));
  });
}

test('still rejects inline operations beside a Starter Path Item reference', async (t) => {
  const result = await runFixture(t, contract(), {
    mode: 'new',
    root: 'openapi: 3.2.0\npaths:\n  /health:\n    $ref: paths/health.yaml\n    get: {}\n',
    files: { 'openapi/paths/health.yaml': JSON.stringify(contract().paths['/health']) },
  });
  expectFailed(result, 'layout.new');
});
