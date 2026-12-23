#!/usr/bin/env node
'use strict'

const express = require('express')
const path = require('path')
const Playwright = require('codeceptjs/lib/helper/Playwright')

// Nezachycená výjimka ani odmítnutý Promise nejsou pro Playwright zpráva konzole, ale událost weberror, kterou helper
// nesbírá. Přidávají se k logům konzole ve stejném tvaru (typ error), modul je tak vyhodnotí jako chybu konzole.
class BrowserHelper extends Playwright {
  pageErrors = []
  watchedContexts = new WeakSet()

  async _setPage(page) {
    if (this.browserContext && !this.watchedContexts.has(this.browserContext)) {
      this.watchedContexts.add(this.browserContext)
      this.browserContext.on('weberror', webError => this.pageErrors.push(pageErrorLog(webError)))
    }
    return super._setPage(page)
  }

  async grabBrowserLogs() {
    return [...await super.grabBrowserLogs(), ...this.pageErrors.splice(0)]
  }
}

function pageErrorLog(webError) {
  const error = webError.error()
  const source = String(error?.stack ?? '').match(/https?:\/\/[^\s()]+:\d+:\d+/)
  return {
    _event: {
      type: 'error',
      text: `Nezachycená výjimka: ${error?.name ?? 'Error'}: ${error?.message ?? error}`,
      location: { url: source ? source[0] : webError.page()?.url() ?? '' },
    },
  }
}

const port = Number(process.env.PORT || 8191)

let playwright = null
const tests = new Map()

process.on('unhandledRejection', reason => console.error('Unhandled rejection:', reason))
process.on('uncaughtException', error => console.error('Uncaught exception:', error))

function errorMessage(error) {
  if (error && typeof error.inspect === 'function') return error.inspect()
  return error?.message ?? String(error)
}

// helper čte z testu artifacts, meta a opts - test neznámý serveru (modul spadl před hookem before) nesmí shodit hook
function getTest(id, title) {
  if (!tests.has(id)) tests.set(id, { title: title ?? String(id), artifacts: {}, meta: {}, opts: {} })
  return tests.get(id)
}

// výsledek akce může být objekt Playwrightu s cyklickými odkazy
function send(res, status, body) {
  try {
    res.status(status).json(body)
  } catch (error) {
    res.status(status).json({ ...body, result: null })
  }
}

async function stopBrowser() {
  if (!playwright?.isRunning) return
  try {
    await playwright._stopBrowser()
  } catch (error) {
    console.error('Stopping browser failed:', errorMessage(error))
  }
}

async function saveFailureScreenshot(id, test) {
  if (!playwright.page) return
  const fileName = `${id}_failed.png`
  try {
    await playwright.saveScreenshot(fileName)
    test.artifacts.screenshot = path.join(global.output_dir, fileName)
  } catch (error) {
    console.error('Saving screenshot failed:', errorMessage(error))
  }
}

const hooks = {
  beforeSuite: () => playwright._beforeSuite(),
  afterSuite: () => playwright._afterSuite(),
  before: test => {
    // chyba, která přišla až po posledním kroku předchozího testu, tomuhle nepatří
    playwright.pageErrors = []
    return playwright._before(test)
  },
  passed: test => playwright._passed(test),
  failed: async (test, id) => {
    await saveFailureScreenshot(id, test)
    await playwright._failed(test)
  },
  after: async (test, id) => {
    await playwright._after(test)
    tests.delete(id)
  },
}

const app = express()
app.use(express.json({ limit: '50mb' }))

app.get('/', (req, res) => send(res, 200, { status: 'ok', initialized: playwright !== null }))

// Prohlížeč předchozího běhu (suita, která nedoběhla do _afterSuite) se zavře - jinak v kontejneru zůstane
// běžet další chromium.
app.post('/init', async (req, res) => {
  const config = { ...(req.body.arguments ?? {}) }
  global.output_dir = config.output_dir || './tests/_output'
  global.codecept_dir = config.data_dir || './tests/_data'
  delete config.output_dir
  delete config.data_dir

  await stopBrowser()
  tests.clear()
  playwright = null

  console.log('Init:', config)
  try {
    const helper = new BrowserHelper(config)
    await helper._init()
    playwright = helper
    send(res, 200, { message: 'Playwright initialized' })
  } catch (error) {
    console.error('Init failed:', errorMessage(error))
    send(res, 500, { message: `Playwright init failed: ${errorMessage(error)}` })
  }
})

app.post('/hook', async (req, res) => {
  const { command } = req.body
  const { id, title } = req.body.arguments ?? {}

  if (!playwright) return send(res, 400, { message: 'Playwright is not initialized' })
  if (!Object.hasOwn(hooks, command)) return send(res, 400, { message: `Unknown hook ${command}` })

  const test = id === undefined ? undefined : getTest(id, title)
  try {
    await hooks[command](test, id)
    send(res, 200, { result: null, test })
  } catch (error) {
    console.error(`Hook ${command} failed:`, errorMessage(error))
    send(res, 500, { message: errorMessage(error), test })
  }
})

app.post('/command', async (req, res) => {
  const { command, arguments: args } = req.body

  if (!playwright) return send(res, 400, { message: 'Playwright is not initialized' })
  if (typeof command !== 'string' || !Array.isArray(args)) return send(res, 400, { message: 'Invalid request body' })
  if (typeof playwright[command] !== 'function') return send(res, 400, { message: `Unknown command ${command}` })

  try {
    const result = await playwright[command](...args)
    send(res, 200, { result: result ?? null })
  } catch (error) {
    send(res, 500, { message: errorMessage(error) })
  }
})

const server = app.listen(port, () => console.log(`Playwright server listening on port ${port}`))

async function shutdown() {
  server.close()
  await stopBrowser()
  process.exit(0)
}
process.on('SIGTERM', shutdown)
process.on('SIGINT', shutdown)
