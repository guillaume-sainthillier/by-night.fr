/*
 * Generates the client of the API Platform API, assets/js/api/generated.ts, with orval: a function per operation, named
 * after the operation's name (`api_search` is `apiSearch()`), with its parameters, body and answer typed, sent by
 * assets/js/api/fetcher.ts. The OpenAPI description comes from `bin/console api:openapi:export`. Run
 * `pnpm api:client` after changing an API resource, and commit the file; `pnpm api:client --check` fails when it is out
 * of date (CI).
 *
 * Two changes to the description first:
 * - only plain JSON is kept, as the fetcher asks for and sends it: with JSON-LD too, every answer would be a union
 * - API Platform lists as required only the properties with a constraint (NotNull, NotBlank...), so every property of
 *   an answer would be optional. An answer leaves out its null values (skip_null_values) and nothing else: the
 *   properties of the answers' schemas that cannot be null are marked required. The request bodies stay as described.
 */
import { execFileSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { generate } from 'orval'

const rootDir = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const output = resolve(rootDir, 'assets/js/api/generated.ts')
const check = process.argv.includes('--check')

const REF_PREFIX = '#/components/schemas/'
const METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace']
const JSON_TYPE = 'application/json'

const operationsOf = (spec) =>
    Object.values(spec.paths ?? {}).flatMap((item) => METHODS.map((method) => item[method]).filter(Boolean))

const mediaSchemas = (content) => Object.values(content ?? {}).map((media) => media.schema)

const isNullable = (schema) =>
    schema.nullable === true ||
    schema.type === 'null' ||
    (Array.isArray(schema.type) && schema.type.includes('null')) ||
    [...(schema.anyOf ?? []), ...(schema.oneOf ?? [])].some(isNullable)

/** Calls `visit` on the schema and every schema under it, those of its references included, once each */
function walk(spec, schema, visit, seen = new Set()) {
    if (schema === null || typeof schema !== 'object' || seen.has(schema)) {
        return
    }
    seen.add(schema)
    if (typeof schema.$ref === 'string' && schema.$ref.startsWith(REF_PREFIX)) {
        walk(spec, spec.components?.schemas?.[schema.$ref.slice(REF_PREFIX.length)], visit, seen)

        return
    }
    visit(schema)
    for (const child of [
        ...Object.values(schema.properties ?? {}),
        ...(schema.allOf ?? []),
        ...(schema.anyOf ?? []),
        ...(schema.oneOf ?? []),
        schema.items,
        schema.additionalProperties,
    ]) {
        walk(spec, child, visit, seen)
    }
}

function keepJsonOnly(spec) {
    for (const operation of operationsOf(spec)) {
        for (const holder of [operation.requestBody, ...Object.values(operation.responses ?? {})]) {
            if (holder?.content?.[JSON_TYPE]) {
                holder.content = { [JSON_TYPE]: holder.content[JSON_TYPE] }
            }
        }
    }

    return spec
}

function requireAnswersProperties(spec) {
    const operations = operationsOf(spec)
    const requestSchemas = new Set()
    for (const operation of operations) {
        for (const schema of mediaSchemas(operation.requestBody?.content)) {
            walk(spec, schema, (node) => requestSchemas.add(node))
        }
    }
    for (const operation of operations) {
        for (const response of Object.values(operation.responses ?? {})) {
            for (const schema of mediaSchemas(response.content)) {
                walk(spec, schema, (node) => {
                    // A schema of a request body too: its properties may be left out there
                    if (requestSchemas.has(node) || !node.properties) {
                        return
                    }
                    const required = new Set(node.required ?? [])
                    for (const [name, property] of Object.entries(node.properties)) {
                        if (!isNullable(property)) {
                            required.add(name)
                        }
                    }
                    node.required = [...required]
                })
            }
        }
    }

    return spec
}

const read = (file) => (existsSync(file) ? readFileSync(file, 'utf8') : null)

const dir = mkdtempSync(join(tmpdir(), 'openapi-'))
const before = read(output)
try {
    // Through a file: the console may print more than the JSON on its output
    const spec = join(dir, 'openapi.json')
    execFileSync('php', ['bin/console', 'api:openapi:export', `--output=${spec}`], { cwd: rootDir, stdio: 'ignore' })

    await generate(
        {
            input: {
                target: spec,
                override: { transformer: (document) => requireAnswersProperties(keepJsonOnly(document)) },
            },
            output: {
                target: output,
                client: 'fetch',
                mode: 'single',
                prettier: false,
                override: {
                    // Object types, not interfaces: they stand for a Record<string, unknown> (the autocompletes' records)
                    useTypeOverInterfaces: true,
                    mutator: { path: resolve(rootDir, 'assets/js/api/fetcher.ts'), name: 'fetcher' },
                    // The functions resolve to the answer's body; the fetcher rejects the others
                    fetch: { includeHttpResponseReturnType: false },
                },
            },
        },
        rootDir
    )
} finally {
    rmSync(dir, { recursive: true, force: true })
}

if (check && read(output) !== before) {
    if (before === null) {
        rmSync(output)
    } else {
        writeFileSync(output, before)
    }
    console.error('assets/js/api/generated.ts is out of date: run pnpm api:client and commit it')
    process.exit(1)
}
