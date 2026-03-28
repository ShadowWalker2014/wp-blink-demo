/**
 * Blink AI Agent Demo
 * Full-featured agent UI: streaming, tool calls, chat history, model selector.
 */

// ── Config ─────────────────────────────────────────────────────────
const configEl = document.getElementById('blink-config')
if (!configEl) throw new Error('[Blink Agent] Missing blink-config')
const CONFIG   = JSON.parse(configEl.textContent)
const { createClient } = await import(CONFIG.sdkUrl)
const blink = createClient({ projectId: CONFIG.projectId, publishableKey: CONFIG.publishableKey })
window.__blink = blink

// Wait for auth
try {
  if (typeof blink.auth?.initialize === 'function') await blink.auth.initialize()
} catch (e) { console.warn('[Blink Agent] Auth init:', e) }

// Fetch agent config from WordPress
const AGENT_CFG = await fetch('/wp-json/blink/v1/agent-config/').then(r => r.json()).catch(() => ({
  system: 'You are a helpful AI research agent. Search the web, generate images, run code.',
  default_model: 'google/gemini-3-flash',
  models: ['google/gemini-3-flash', 'anthropic/claude-sonnet-4.6', 'openai/gpt-5.2'],
  tools: ['web_search', 'fetch_url', 'generate_image', 'generate_video', 'run_code'],
  model_labels: {},
  tool_labels: {},
}))

const STORAGE_KEY = `blink_agent_chats_${CONFIG.projectId}`
const CHAT_TABLE  = 'agent_chats'
const SUGGESTIONS = [
  'Search for the latest AI news and summarize the top 5 stories',
  'Generate an image of a futuristic WordPress hero section',
  'Write and run Python to find prime numbers up to 100',
]
const TOOL_META = {
  web_search:     { icon: '🔍', label: 'Web Search',     color: 'tool-web_search' },
  fetch_url:      { icon: '🌐', label: 'Fetch URL',       color: 'tool-fetch_url' },
  run_code:       { icon: '💻', label: 'Run Code',        color: 'tool-run_code' },
  generate_image: { icon: '🎨', label: 'Generate Image',  color: 'tool-generate_image' },
  edit_image:     { icon: '✏️', label: 'Edit Image',      color: 'tool-generate_image' },
  generate_video: { icon: '🎬', label: 'Generate Video',  color: 'tool-generate_video' },
  image_to_video: { icon: '🎥', label: 'Image to Video',  color: 'tool-generate_video' },
}

// ── State ───────────────────────────────────────────────────────────
let currentChatId = null
let isStreaming    = false
let abortCtrl      = null

// ── LocalStorage helpers ────────────────────────────────────────────
function loadChats() {
  try { return JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]') } catch { return [] }
}
function saveChats(chats) {
  try { localStorage.setItem(STORAGE_KEY, JSON.stringify(chats)) } catch {}
}
function getChat(id) { return loadChats().find(c => c.id === id) || null }
function upsertChat(chat) {
  const chats = loadChats()
  const idx = chats.findIndex(c => c.id === chat.id)
  if (idx >= 0) chats[idx] = chat
  else chats.unshift(chat)
  saveChats(chats)
  // Best-effort DB persistence
  dbSaveChat(chat)
}
function deleteChat(id) {
  saveChats(loadChats().filter(c => c.id !== id))
  // Remove from DB
  dbDeleteChat(id)
}
function genId() { return 'chat_' + Math.random().toString(36).slice(2, 10) }

// ── DB helpers for chat persistence ─────────────────────────────────
function dbSaveChat(chat) {
  if (!blink?.db) return
  const record = {
    id: chat.id,
    title: chat.title || 'New Chat',
    model: chat.model || '',
    messages: JSON.stringify(chat.messages || []),
    created_at: chat.createdAt ? new Date(chat.createdAt).toISOString() : new Date().toISOString(),
  }
  blink.db[CHAT_TABLE].create(record).catch(() =>
    blink.db[CHAT_TABLE].update?.(chat.id, record).catch(() => {})
  )
}
function dbDeleteChat(id) {
  if (!blink?.db) return
  blink.db[CHAT_TABLE].delete(id).catch(() => {})
}

// ── Markdown renderer ───────────────────────────────────────────────
function md(text) {
  if (!text) return ''
  const esc = s => s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')

  // Extract code blocks first
  const blocks = []
  let out = text.replace(/```([\w]*)\n?([\s\S]*?)```/g, (_, lang, code) => {
    blocks.push(`<pre><code class="language-${esc(lang)}">${esc(code.trim())}</code></pre>`)
    return `\x00CODE${blocks.length - 1}\x00`
  })
  out = esc(out)
  out = out.replace(/\x00CODE(\d+)\x00/g, (_, i) => blocks[+i])
  out = out.replace(/`([^`\n]+)`/g, '<code>$1</code>')
  out = out.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
  out = out.replace(/\*(.+?)\*/g, '<em>$1</em>')
  out = out.replace(/^### (.+)$/gm, '<h3>$1</h3>')
  out = out.replace(/^## (.+)$/gm, '<h2>$1</h2>')
  out = out.replace(/^# (.+)$/gm, '<h1>$1</h1>')
  out = out.replace(/^&gt; (.+)$/gm, '<blockquote>$1</blockquote>')
  out = out.replace(/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/g, (_, t, u) =>
    `<a href="${esc(u)}" target="_blank" rel="noopener">${t}</a>`)
  out = out.replace(/^[-*] (.+)$/gm, '<li>$1</li>')
  out = out.replace(/(<li>.*<\/li>\n?)+/g, s => `<ul>${s}</ul>`)
  out = out.replace(/^\d+\. (.+)$/gm, '<li>$1</li>')
  out = out.replace(/(<li>.*<\/li>\n?)+/g, s => {
    if (s.includes('<ul>')) return s
    return `<ol>${s}</ol>`
  })
  out = out.replace(/\n\n+/g, '<br><br>')
  out = out.replace(/\n/g, '<br>')
  return out
}

// ── Render helpers ───────────────────────────────────────────────────
function el(tag, attrs = {}, ...children) {
  const e = document.createElement(tag)
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'className') e.className = v
    else if (k === 'innerHTML') e.innerHTML = v
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v)
    else e.setAttribute(k, v)
  }
  for (const c of children.flat()) {
    if (typeof c === 'string') e.insertAdjacentHTML('beforeend', c)
    else if (c) e.appendChild(c)
  }
  return e
}

// ── App DOM refs ─────────────────────────────────────────────────────
const app = document.querySelector('.blink-agent-app')
if (!app) throw new Error('[Blink Agent] No .blink-agent-app element found')

function buildApp() {
  app.innerHTML = `
    <div class="blink-agent-layout">
      <aside class="blink-agent-sidebar">
        <a href="/demos/" class="blink-agent-back">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
          Back to Demos
        </a>
        <div class="blink-agent-sidebar-header">
          <div class="blink-agent-brand">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
            AI Agent
          </div>
          <button class="blink-agent-new-btn" id="ag-new-btn">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            New
          </button>
        </div>
        <div class="blink-agent-search-wrap">
          <input class="blink-agent-search-input" id="ag-search" placeholder="Search chats…" type="text" />
        </div>
        <div class="blink-agent-chat-list" id="ag-chat-list"></div>
      </aside>

      <main class="blink-agent-main">
        <div class="blink-agent-topbar">
          <select class="blink-agent-model-select" id="ag-model-select"></select>
          <div class="blink-agent-topbar-title">Research &amp; Creation Agent</div>
          <div class="blink-agent-tool-badges" id="ag-tool-badges"></div>
        </div>
        <div class="blink-agent-messages" id="ag-messages"></div>
        <div class="blink-agent-input-area">
          <div class="blink-agent-input-box">
            <textarea class="blink-agent-textarea" id="ag-textarea" rows="1"
              placeholder="Ask me anything — search the web, generate images, run code…"></textarea>
            <button class="blink-agent-stop-btn" id="ag-stop-btn" title="Stop">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><rect x="4" y="4" width="16" height="16" rx="2"/></svg>
            </button>
            <button class="blink-agent-send-btn" id="ag-send-btn" title="Send (Enter)">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            </button>
          </div>
          <div class="blink-agent-input-footer">
            <span>Enter to send · Shift+Enter for newline</span>
          </div>
        </div>
      </main>
    </div>
  `

  // Populate model selector — guard against null/undefined from server
  const sel = document.getElementById('ag-model-select')
  for (const m of AGENT_CFG.models ?? []) {
    const label = AGENT_CFG.model_labels?.[m] || m.split('/')[1] || m
    const opt = document.createElement('option')
    opt.value = m
    opt.textContent = label
    if (m === AGENT_CFG.default_model) opt.selected = true
    sel.appendChild(opt)
  }

  // Tool badges — guard against null/undefined
  const badgesEl = document.getElementById('ag-tool-badges')
  for (const t of AGENT_CFG.tools ?? []) {
    const meta = TOOL_META[t]
    if (meta) badgesEl.innerHTML += `<span class="blink-agent-tool-badge">${meta.icon} ${meta.label}</span>`
  }

  // Wire events
  document.getElementById('ag-new-btn').onclick     = () => openNewChat()
  document.getElementById('ag-send-btn').onclick    = sendMessage
  document.getElementById('ag-stop-btn').onclick    = stopStreaming
  document.getElementById('ag-search').oninput      = e => renderChatList(e.target.value)
  document.getElementById('ag-textarea').onkeydown  = e => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage() }
  }
  // Auto-resize textarea
  document.getElementById('ag-textarea').oninput = function() {
    this.style.height = 'auto'
    this.style.height = Math.min(this.scrollHeight, 160) + 'px'
  }

  renderChatList()
  openNewChat()
}

// ── Chat list ─────────────────────────────────────────────────────────
function renderChatList(filter = '') {
  const listEl = document.getElementById('ag-chat-list')
  if (!listEl) return
  const chats = loadChats()
  const filtered = filter ? chats.filter(c => c.title.toLowerCase().includes(filter.toLowerCase())) : chats

  if (filtered.length === 0) {
    listEl.innerHTML = `<p style="padding:16px;font-size:12px;color:var(--ag-fg3);text-align:center">${filter ? 'No results' : 'No chats yet'}</p>`
    return
  }

  // Group by date
  const now = new Date()
  const groups = { Today: [], Yesterday: [], 'This Week': [], Older: [] }
  for (const chat of filtered) {
    const d = new Date(chat.createdAt)
    const diffDays = Math.floor((now - d) / 864e5)
    if (diffDays === 0) groups.Today.push(chat)
    else if (diffDays === 1) groups.Yesterday.push(chat)
    else if (diffDays < 7) groups['This Week'].push(chat)
    else groups.Older.push(chat)
  }

  listEl.innerHTML = ''
  for (const [label, items] of Object.entries(groups)) {
    if (!items.length) continue
    listEl.insertAdjacentHTML('beforeend', `<div class="blink-agent-date-label">${label}</div>`)
    for (const chat of items) {
      const item = el('div', {
        className: `blink-agent-chat-item ${chat.id === currentChatId ? 'active' : ''}`,
        onclick: () => openChat(chat.id),
      },
        el('div', { className: 'blink-agent-chat-icon' }, '✦'),
        el('div', { className: 'blink-agent-chat-info' },
          el('div', { className: 'blink-agent-chat-title' }, chat.title || 'New Chat'),
          el('div', { className: 'blink-agent-chat-time' }, formatTime(chat.createdAt))
        ),
        el('button', {
          className: 'blink-agent-chat-delete',
          title: 'Delete',
          onclick: (e) => { e.stopPropagation(); deleteChat(chat.id); if (chat.id === currentChatId) openNewChat(); else renderChatList() }
        }, '×')
      )
      listEl.appendChild(item)
    }
  }
}

function formatTime(ts) {
  const d = new Date(ts)
  const diff = Date.now() - ts
  if (diff < 3600000) return `${Math.floor(diff/60000)}m ago`
  if (diff < 86400000) return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
  return d.toLocaleDateString([], { month: 'short', day: 'numeric' })
}

// ── Open / create chats ────────────────────────────────────────────────
function openNewChat() {
  currentChatId = null
  renderMessages([])
  renderChatList()
  document.getElementById('ag-textarea')?.focus()
}

function openChat(id) {
  const chat = getChat(id)
  if (!chat) return
  currentChatId = id
  renderMessages(chat.messages)
  renderChatList()
  // Scroll to bottom
  const msgsEl = document.getElementById('ag-messages')
  if (msgsEl) requestAnimationFrame(() => { msgsEl.scrollTop = msgsEl.scrollHeight })
}

// ── Message rendering ───────────────────────────────────────────────────
function renderMessages(messages) {
  const msgsEl = document.getElementById('ag-messages')
  if (!msgsEl) return
  msgsEl.innerHTML = ''

  if (messages.length === 0) {
    msgsEl.innerHTML = `
      <div class="blink-agent-welcome">
        <div class="blink-agent-welcome-icon">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
          </div>
          <h2>AI Research Agent</h2>
          <p>Search the web, generate images, run code — all from a single prompt. Powered by frontier models via the Blink AI Gateway.</p>
        <div class="blink-agent-welcome-suggestions">
          ${SUGGESTIONS.map(s => `<button class="blink-agent-suggestion" data-msg="${escAttr(s)}">${s}</button>`).join('')}
        </div>
      </div>`

    msgsEl.querySelectorAll('.blink-agent-suggestion').forEach(btn => {
      btn.onclick = () => {
        const textarea = document.getElementById('ag-textarea')
        if (textarea) {
          textarea.value = btn.dataset.msg
          textarea.dispatchEvent(new Event('input'))
          sendMessage()
        }
      }
    })
    return
  }

  for (const msg of messages) appendMessageEl(msgsEl, msg)
  requestAnimationFrame(() => { msgsEl.scrollTop = msgsEl.scrollHeight })
}

function appendMessageEl(msgsEl, msg) {
  if (msg.role === 'user') {
    msgsEl.insertAdjacentHTML('beforeend', `
      <div class="blink-agent-msg blink-agent-msg-user">
        <div class="blink-agent-msg-bubble">${escHtml(msg.content)}</div>
      </div>`)
  } else {
    const row = document.createElement('div')
    row.className = 'blink-agent-msg blink-agent-msg-assistant'
    row.innerHTML = `
      <div class="blink-agent-msg-avatar">✦</div>
      <div class="blink-agent-msg-bubble" data-msg-id="${msg.id || ''}">
        ${renderMsgParts(msg)}
      </div>`
    msgsEl.appendChild(row)
  }
}

function renderMsgParts(msg) {
  let html = ''
  const parts = msg.parts || []

  // Render tool invocations first (in order)
  for (const part of parts) {
    if (part.type === 'tool-invocation') {
      html += renderToolCard(part)
    }
  }
  // Then text
  if (msg.content) {
    html += `<div class="blink-agent-msg-text">${md(msg.content)}</div>`
  }
  return html || `<div class="blink-agent-msg-text">${md(msg.content || '')}</div>`
}

function renderToolCard(part) {
  const meta = TOOL_META[part.toolName] || { icon: '⚙', label: part.toolName, color: '' }
  const isError = part.state === 'error'
  const isDone  = part.state === 'output-available' || part.state === 'result'
  const status  = isError ? 'error' : isDone ? 'done' : 'running'
  const statusText = isError ? '✗ Error' : isDone ? '✓ Done' : '⟳ Running…'

  let summary = ''
  if (part.input) {
    const firstVal = Object.values(part.input)[0]
    if (typeof firstVal === 'string') summary = firstVal.slice(0, 60) + (firstVal.length > 60 ? '…' : '')
  }

  let bodyHtml = ''
  if (isError) {
    bodyHtml = `<div style="color:#ef4444;font-size:12px;padding:4px 0">${escHtml(part.output?.error || 'Tool failed')}</div>`
  } else if (isDone && part.output) bodyHtml = renderToolOutput(part.toolName, part.input, part.output)
  else if (isDone && part.result)  bodyHtml = renderToolOutput(part.toolName, part.input, part.result)

  return `<div class="blink-agent-tool-card" data-tool-call="${escAttr(part.toolCallId)}">
    <div class="blink-agent-tool-header" onclick="this.closest('.blink-agent-tool-card').classList.toggle('collapsed')">
      <span class="blink-agent-tool-icon ${meta.color}">${meta.icon}</span>
      <span class="blink-agent-tool-name">${meta.label}</span>
      <span class="blink-agent-tool-summary">${escHtml(summary)}</span>
      <span class="blink-agent-tool-status ${status}">${statusText}</span>
      <span class="blink-agent-tool-toggle">▼</span>
    </div>
    ${bodyHtml ? `<div class="blink-agent-tool-body">${bodyHtml}</div>` : ''}
  </div>`
}

function renderToolOutput(toolName, input, output) {
  if (!output) return ''
  try {
    if (toolName === 'web_search') {
      const results = Array.isArray(output) ? output : (output.results || output.data || [])
      if (!results.length) return `<div style="color:var(--ag-fg3);font-size:12px">No results found</div>`
      return results.slice(0, 5).map(r => `
        <div class="blink-agent-search-result">
          <div class="blink-agent-search-result-title">${escHtml(r.title || r.name || '')}</div>
          <div class="blink-agent-search-result-url">${escHtml(r.url || r.link || '')}</div>
          <div class="blink-agent-search-result-snippet">${escHtml(r.snippet || r.text || r.description || '')}</div>
        </div>`).join('')
    }

    if (toolName === 'fetch_url') {
      const text = typeof output === 'string' ? output : (output.content || output.text || JSON.stringify(output))
      return `<div style="color:var(--ag-fg2);font-size:12px;line-height:1.5;max-height:120px;overflow:auto">${escHtml(text.slice(0, 600))}${text.length > 600 ? '…' : ''}</div>`
    }

    if (toolName === 'generate_image' || toolName === 'edit_image') {
      const url = output.url || output.imageUrl || (Array.isArray(output) ? output[0]?.url : null)
        || (output.data?.[0]?.url)
      if (url) return `<img class="blink-agent-generated-img" src="${escAttr(url)}" alt="Generated image" loading="lazy" />`
      return `<div style="color:var(--ag-fg3);font-size:12px">Image generated</div>`
    }

    if (toolName === 'generate_video' || toolName === 'image_to_video') {
      const url = output.url || output.videoUrl || output.result?.video?.url
      if (url) return `<video class="blink-agent-generated-video" src="${escAttr(url)}" controls></video>`
      return `<div style="color:var(--ag-fg3);font-size:12px">Video generated</div>`
    }

    if (toolName === 'run_code') {
      const code = input?.code || ''
      const out  = typeof output === 'string' ? output : (output.output || output.stdout || JSON.stringify(output))
      return `${code ? `<div class="blink-agent-code-block">${escHtml(code)}</div>` : ''}
              <div class="blink-agent-code-output">${escHtml(out)}</div>`
    }

    // Default: pretty-print JSON
    return `<pre style="font-size:11px;color:var(--ag-fg2);overflow:auto;max-height:120px">${escHtml(JSON.stringify(output, null, 2).slice(0, 800))}</pre>`
  } catch {
    return `<div style="color:var(--ag-fg3);font-size:12px">Result received</div>`
  }
}

// ── Send message / streaming ────────────────────────────────────────────
async function sendMessage() {
  if (isStreaming) return
  const textarea = document.getElementById('ag-textarea')
  const text = textarea.value.trim()
  if (!text) return

  // Auth check
  const hasAuth = () => {
    try { if (typeof blink.auth?.getToken === 'function' && blink.auth.getToken()) return true } catch {}
    try { if (localStorage.getItem(`blink_tokens_${CONFIG.projectId}`)) return true } catch {}
    return false
  }

  const msgsEl = document.getElementById('ag-messages')
  if (!hasAuth()) {
    // Only inject auth prompt if not already shown (prevents silent "nothing happens" on repeated sends)
    if (!msgsEl.querySelector('.blink-agent-auth')) {
      msgsEl.innerHTML = `
        <div class="blink-agent-auth">
          <div class="blink-agent-welcome-icon" style="background:linear-gradient(135deg,#27272a,#3f3f46)">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#a1a1aa" stroke-width="1.8"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
          </div>
          <h2>Sign in to use the Agent</h2>
          <p>The AI Agent requires authentication to use AI credits.<br>Sign in with your Blink account to continue.</p>
          <button class="blink-agent-signin-btn" id="ag-signin-btn">Sign in with Blink</button>
        </div>`

      // Direct URL navigation — most reliable, no SDK dependency, no popup risk
      const signInUrl = `https://blink.new/auth?redirect_url=${encodeURIComponent(location.href)}&project_id=${CONFIG.projectId}`
      const btn = document.getElementById('ag-signin-btn')
      if (btn) btn.addEventListener('click', () => { window.location.href = signInUrl })
    }
    return
  }

  textarea.value = ''
  textarea.style.height = 'auto'

  // Ensure chat exists
  if (!currentChatId) {
    currentChatId = genId()
    const title = text.slice(0, 60) + (text.length > 60 ? '…' : '')
    upsertChat({ id: currentChatId, title, model: getSelectedModel(), messages: [], createdAt: Date.now() })
  }

  const chat = getChat(currentChatId)
  const messages = chat?.messages || []

  // Add user message
  const userMsg = { id: genId(), role: 'user', content: text, parts: [{ type: 'text', text }] }
  messages.push(userMsg)
  appendMessageEl(msgsEl, userMsg)
  msgsEl.querySelector('.blink-agent-welcome')?.remove()
  msgsEl.scrollTop = msgsEl.scrollHeight

  // Thinking indicator
  const thinkingEl = document.createElement('div')
  thinkingEl.className = 'blink-agent-msg blink-agent-msg-assistant'
  thinkingEl.innerHTML = `
    <div class="blink-agent-msg-avatar">✦</div>
    <div class="blink-agent-msg-bubble">
      <div class="blink-agent-thinking">
        <div class="blink-agent-thinking-dots"><span></span><span></span><span></span></div>
        <span>Thinking…</span>
      </div>
    </div>`
  msgsEl.appendChild(thinkingEl)
  msgsEl.scrollTop = msgsEl.scrollHeight

  // Set streaming state
  isStreaming = true
  abortCtrl = new AbortController()
  document.getElementById('ag-send-btn').disabled = true
  document.getElementById('ag-stop-btn').classList.add('visible')

  // Build assistant message container
  const assistantMsgId = genId()
  const assistantMsg   = { id: assistantMsgId, role: 'assistant', content: '', parts: [] }
  const toolCalls      = {} // toolCallId → { toolName, argsText, args, result, state }

  const requestedModel = getSelectedModel()

  try {
    const response = await blink.ai.agent({
      stream: true,
      messages,
      signal: abortCtrl.signal,
      agent: {
        model:     requestedModel,
        system:    AGENT_CFG.system,
        tools:     AGENT_CFG.tools,
        stop_when: [{ type: 'step_count_is', count: 30 }],
      },
    })

    if (!response.ok) throw new Error(`Agent API error: ${response.status}`)

    // Check if gateway used a different model than requested (fallback detection)
    const actualModel = response.headers.get('x-model-id') || response.headers.get('x-model') || null
    if (actualModel && actualModel !== requestedModel) {
      // Update dropdown to reflect what was actually used
      const sel = document.getElementById('ag-model-select')
      if (sel) {
        // Add actual model to list if missing
        if (![...sel.options].some(o => o.value === actualModel)) {
          const opt = document.createElement('option')
          opt.value = actualModel
          opt.textContent = actualModel.split('/')[1] || actualModel
          sel.appendChild(opt)
        }
        sel.value = actualModel
      }
    }

    // Replace thinking with real message row
    thinkingEl.remove()
    const assistantRow = document.createElement('div')
    assistantRow.className = 'blink-agent-msg blink-agent-msg-assistant'
    assistantRow.dataset.msgId = assistantMsgId
    assistantRow.innerHTML = `
      <div class="blink-agent-msg-avatar">✦</div>
      <div class="blink-agent-msg-bubble" id="ab-${assistantMsgId}"></div>`
    msgsEl.appendChild(assistantRow)

    const bubbleEl    = document.getElementById(`ab-${assistantMsgId}`)
    let textEl        = null
    let accText       = ''

    // ── Parse AI SDK v6 UI Message Stream (named JSON events) ──────────
    // Format: data: {"type":"text-delta","delta":"..."}\n\n
    // Ref: pipeUIMessageStreamToResponse in blink-apis
    const reader  = response.body.getReader()
    const decoder = new TextDecoder()
    let buf = ''

    const scroll = () => requestAnimationFrame(() => { msgsEl.scrollTop = msgsEl.scrollHeight })

    while (true) {
      const { done, value } = await reader.read()
      if (done) break
      buf += decoder.decode(value, { stream: true })

      // SSE events are separated by double newline
      const events = buf.split('\n\n')
      buf = events.pop() // keep incomplete event

      for (const event of events) {
        for (const line of event.split('\n')) {
          if (!line.startsWith('data: ')) continue
          const raw = line.slice(6).trim()
          if (raw === '[DONE]') { buf = '' ; break }

          let chunk
          try { chunk = JSON.parse(raw) } catch { continue }

          switch (chunk.type) {

            case 'text-delta': {
              accText += chunk.delta || ''
              assistantMsg.content = accText
              if (!textEl) {
                textEl = document.createElement('div')
                textEl.className = 'blink-agent-msg-text blink-streaming'
                bubbleEl.appendChild(textEl)
              }
              textEl.innerHTML = md(accText)
              scroll()
              break
            }

            case 'text-end': {
              if (textEl) textEl.classList.remove('blink-streaming')
              break
            }

            case 'tool-input-start': {
              const { toolCallId, toolName } = chunk
              if (!toolCallId) break
              toolCalls[toolCallId] = { id: toolCallId, toolName, argsText: '', args: null, output: null, state: 'running' }
              const part = { type: 'tool-invocation', toolCallId, toolName, state: 'running', input: {}, output: null }
              assistantMsg.parts.push(part)
              const cardEl = document.createElement('div')
              cardEl.innerHTML = renderToolCard(part)
              if (cardEl.firstElementChild) bubbleEl.insertBefore(cardEl.firstElementChild, textEl)
              scroll()
              break
            }

            case 'tool-input-delta': {
              const tc = toolCalls[chunk.toolCallId]
              if (tc) tc.argsText += chunk.inputTextDelta || ''
              break
            }

            case 'tool-input-available': {
              const { toolCallId, toolName, input } = chunk
              if (!toolCallId) break

              // If tool wasn't announced via tool-input-start, create it now
              if (!toolCalls[toolCallId]) {
                toolCalls[toolCallId] = { id: toolCallId, toolName, argsText: '', args: null, output: null, state: 'running' }
                const part = { type: 'tool-invocation', toolCallId, toolName, state: 'running', input: input || {}, output: null }
                assistantMsg.parts.push(part)
                const cardEl = document.createElement('div')
                cardEl.innerHTML = renderToolCard(part)
                if (cardEl.firstElementChild) bubbleEl.insertBefore(cardEl.firstElementChild, textEl)
                scroll()
              } else {
                toolCalls[toolCallId].args = input
                const partIdx = assistantMsg.parts.findIndex(p => p.toolCallId === toolCallId)
                if (partIdx >= 0) {
                  assistantMsg.parts[partIdx].input = input || {}
                  const card = bubbleEl.querySelector(`[data-tool-call="${toolCallId}"]`)
                  if (card) {
                    const sum = card.querySelector('.blink-agent-tool-summary')
                    const firstVal = Object.values(input || {})[0]
                    if (sum && typeof firstVal === 'string') {
                      sum.textContent = firstVal.slice(0, 60) + (firstVal.length > 60 ? '…' : '')
                    }
                  }
                }
              }
              break
            }

            case 'tool-output-available': {
              const { toolCallId, output } = chunk
              if (!toolCallId) break
              const tc = toolCalls[toolCallId]
              if (tc) {
                tc.output = output
                tc.state  = 'done'
                const partIdx = assistantMsg.parts.findIndex(p => p.toolCallId === toolCallId)
                if (partIdx >= 0) {
                  assistantMsg.parts[partIdx].output = output
                  assistantMsg.parts[partIdx].state  = 'output-available'
                  const card = bubbleEl.querySelector(`[data-tool-call="${toolCallId}"]`)
                  if (card) card.outerHTML = renderToolCard(assistantMsg.parts[partIdx])
                }
                scroll()
              }
              break
            }

            case 'tool-output-error': {
              const { toolCallId, errorText } = chunk
              if (!toolCallId) break
              const tc = toolCalls[toolCallId]
              if (tc) {
                tc.state = 'error'
                const partIdx = assistantMsg.parts.findIndex(p => p.toolCallId === toolCallId)
                if (partIdx >= 0) {
                  assistantMsg.parts[partIdx].state  = 'error'
                  assistantMsg.parts[partIdx].output = { error: errorText }
                  const card = bubbleEl.querySelector(`[data-tool-call="${toolCallId}"]`)
                  if (card) card.outerHTML = renderToolCard(assistantMsg.parts[partIdx])
                }
              }
              break
            }

            case 'error':
              throw new Error(chunk.errorText || 'Agent stream error')

            case 'finish':
              if (textEl) textEl.classList.remove('blink-streaming')
              break

            // Ignored: start, start-step, finish-step, text-start, reasoning-*,
            //          source-url, source-document, file, message-metadata, abort
          }
        }
      }
    }

    if (textEl) textEl.classList.remove('blink-streaming')

  } catch (err) {
    thinkingEl.remove()
    if (err.name !== 'AbortError') {
      const errEl = document.createElement('div')
      errEl.className = 'blink-agent-msg blink-agent-msg-assistant'
      errEl.innerHTML = `
        <div class="blink-agent-msg-avatar">✦</div>
        <div class="blink-agent-msg-bubble">
          <div style="color:#ef4444;font-size:13px">Error: ${escHtml(err.message || 'Agent failed')}</div>
        </div>`
      msgsEl.appendChild(errEl)
    }
  } finally {
    isStreaming = false
    abortCtrl   = null
    document.getElementById('ag-send-btn').disabled = false
    document.getElementById('ag-stop-btn').classList.remove('visible')
  }

  // Save to localStorage — only if assistant produced actual content
  if (assistantMsg.content || assistantMsg.parts.length > 0) {
    messages.push(assistantMsg)
    upsertChat({ ...getChat(currentChatId), messages })
    renderChatList()
  }
  msgsEl.scrollTop = msgsEl.scrollHeight
}

function stopStreaming() {
  if (abortCtrl) abortCtrl.abort()
}

function getSelectedModel() {
  return document.getElementById('ag-model-select')?.value || AGENT_CFG.default_model
}

// ── Utils ────────────────────────────────────────────────────────────
function escHtml(s) {
  const d = document.createElement('div'); d.textContent = String(s || ''); return d.innerHTML
}
function escAttr(s) { return escHtml(s).replace(/"/g, '&quot;') }

// ── Boot ─────────────────────────────────────────────────────────────
buildApp()
