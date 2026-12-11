#!/usr/bin/env node
/**
 * P4-02: translation key checker.
 *
 * Finds every t('key') used in resources/js and checks it exists in both `ms` (primary,
 * fallbackLng) and `en` in resources/js/i18n.ts.
 *
 *   node scripts/check-i18n.mjs            report; exit 1 if any key is missing in either language
 *   node scripts/check-i18n.mjs --json     machine-readable report
 *
 * Keys built at runtime (t(`aging.${key}`)) cannot be checked one by one; the checker only
 * requires that at least one key with the same static prefix exists, and lists them.
 */
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

const root = new URL('..', import.meta.url).pathname
const i18nPath = join(root, 'resources/js/i18n.ts')
const srcDir = join(root, 'resources/js')

function loadResources() {
    const src = readFileSync(i18nPath, 'utf8')
    const start = src.indexOf('const resources = {')
    const end = src.indexOf('\n};', start)
    if (start === -1 || end === -1) throw new Error('Could not find `const resources = {...};` in i18n.ts')
    const literal = src.slice(start + 'const resources = '.length, end + 2)
    // The literal is plain JavaScript (no TypeScript syntax inside).
    return new Function(`return (${literal});`)()
}

function walk(dir, out = []) {
    for (const name of readdirSync(dir)) {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) walk(path, out)
        else if (/\.(tsx|ts|jsx|js)$/.test(name) && path !== i18nPath) out.push(path)
    }
    return out
}

// t('key'), t("key"), t(`key`), optionally followed by a fallback: t('key', 'Default') / t('key', { … })
const CALL = /(?<![\w.$])(?:i18n\.)?t\(\s*(['"`])((?:\\.|(?!\1)[^\\])*?)\1\s*(,\s*(['"`{]))?/g

function collectUsages() {
    const keys = new Map() // key -> { files:Set, fallback:boolean }
    const dynamic = new Map() // prefix -> Set(files)

    for (const file of walk(srcDir)) {
        const src = readFileSync(file, 'utf8')
        for (const m of src.matchAll(CALL)) {
            const [, quote, key, fallbackPart] = m
            const rel = relative(root, file)
            if (quote === '`' && key.includes('${')) {
                const prefix = key.slice(0, key.indexOf('${'))
                if (!dynamic.has(prefix)) dynamic.set(prefix, new Set())
                dynamic.get(prefix).add(rel)
                continue
            }
            if (!key || /\s/.test(key) && !key.includes('.')) continue // not a translation key
            const entry = keys.get(key) ?? { files: new Set(), fallback: false }
            entry.files.add(rel)
            entry.fallback ||= Boolean(fallbackPart)
            keys.set(key, entry)
        }
    }
    return { keys, dynamic }
}

const resources = loadResources()
const langs = { ms: resources.ms.translation, en: resources.en.translation }
const { keys, dynamic } = collectUsages()

const missing = { ms: [], en: [] }
for (const [key, info] of [...keys].sort(([a], [b]) => a.localeCompare(b))) {
    for (const lang of ['ms', 'en']) {
        if (!(key in langs[lang])) missing[lang].push({ key, fallback: info.fallback, files: [...info.files] })
    }
}

const dynamicProblems = []
for (const [prefix, files] of dynamic) {
    for (const lang of ['ms', 'en']) {
        if (!Object.keys(langs[lang]).some((k) => k.startsWith(prefix))) {
            dynamicProblems.push({ prefix, lang, files: [...files] })
        }
    }
}

const onlyIn = {
    ms: Object.keys(langs.ms).filter((k) => !(k in langs.en)),
    en: Object.keys(langs.en).filter((k) => !(k in langs.ms)),
}

if (process.argv.includes('--json')) {
    console.log(JSON.stringify({ used: keys.size, missing, dynamicProblems, onlyIn }, null, 2))
} else {
    console.log(`Translation keys used: ${keys.size} (+ ${dynamic.size} dynamic prefixes)`)
    for (const lang of ['ms', 'en']) {
        const list = missing[lang]
        console.log(`\nMissing in ${lang}: ${list.length}`)
        for (const { key, fallback, files } of list) {
            console.log(`  ${key}${fallback ? '  (has inline fallback)' : ''}  — ${files[0]}${files.length > 1 ? ` +${files.length - 1}` : ''}`)
        }
    }
    for (const { prefix, lang, files } of dynamicProblems) {
        console.log(`\nNo ${lang} keys for dynamic prefix "${prefix}" — ${files[0]}`)
    }
    for (const lang of ['ms', 'en']) {
        if (onlyIn[lang].length) console.log(`\nDefined only in ${lang}: ${onlyIn[lang].length} (${onlyIn[lang].slice(0, 8).join(', ')}${onlyIn[lang].length > 8 ? ', …' : ''})`)
    }
}

const failed = missing.ms.length + missing.en.length + dynamicProblems.length + onlyIn.ms.length + onlyIn.en.length
// exitCode, not exit(): exit() can cut off piped output that has not been flushed yet.
if (failed) {
    console.error(`\n✗ ${failed} translation problem(s).`)
    process.exitCode = 1
} else {
    console.log('\n✓ All translation keys exist in ms and en.')
}
