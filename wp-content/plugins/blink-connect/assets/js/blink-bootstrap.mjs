const configEl = document.getElementById('blink-config')
if (!configEl) throw new Error('[Blink] Missing config element')

const config = JSON.parse(configEl.textContent)
const { createClient } = await import(config.sdkUrl)

const blink = createClient({
  projectId: config.projectId,
  publishableKey: config.publishableKey || undefined,
})

window.__blink = blink

// Wait for SDK auth initialization to complete.
// Critical for OAuth redirect (?access_token=... in URL):
// initialize() → extracts URL tokens → validates via /api/auth/me → sets authState.
// Without awaiting this, hasAuth() fires before tokens are in memory and returns false.
try {
  if (typeof blink.auth?.initialize === 'function') {
    await blink.auth.initialize()
  } else {
    await new Promise(r => setTimeout(r, 500))
  }
} catch (e) {
  console.warn('[Blink] Auth init error:', e)
}

// ─── Whiteboard constants (must be defined before mount calls — no TDZ) ───
const WB_W      = 1200
const WB_H      = 675
const WB_COLORS = ['#ef4444','#f97316','#eab308','#22c55e','#3b82f6','#8b5cf6','#ec4899','#06b6d4','#1a1a1a']
const WB_SIZES  = [3, 6, 14]
let   _rtWidgetCounter = 0

document.querySelectorAll('.blink-chat-widget').forEach(el => mountChatWidget(el, blink))
document.querySelectorAll('.blink-image-gen-widget').forEach(el => mountImageGenWidget(el, blink))
document.querySelectorAll('.blink-form-widget').forEach(el => mountFormWidget(el, blink))
document.querySelectorAll('.blink-auth-widget').forEach(el => mountAuthWidget(el, blink))
document.querySelectorAll('.blink-realtime-widget').forEach(el => mountRealtimeWidget(el, blink))
document.querySelectorAll('.blink-whiteboard-widget').forEach(el => mountWhiteboardWidget(el, blink))

// ─── Auth helpers ───

function triggerLogin(blink) {
  if (typeof blink.auth?.login === 'function') {
    blink.auth.login(location.href)
  } else {
    location.href = `https://blink.new/auth?redirect_url=${encodeURIComponent(location.href)}&project_id=${config.projectId}`
  }
}

function hasAuth() {
  // Primary: SDK in-memory token (set synchronously during initialize())
  if (typeof blink?.auth?.getToken === 'function' && blink.auth.getToken()) return true
  // Fallback: localStorage (persisted from previous session)
  try { if (localStorage.getItem(`blink_tokens_${config.projectId}`)) return true } catch {}
  return false
}

function renderSignInPrompt(el, blink, msg) {
  el.innerHTML = `<div class="blink-auth-prompt">
    <p>${msg || 'Sign in to use this feature'}</p>
    <button class="blink-auth-btn" type="button">Sign in with Blink</button>
  </div>`
  el.querySelector('.blink-auth-btn').onclick = () => triggerLogin(blink)
}

// ─── Error handling ───

function isAuthError(err) {
  if (!err) return false
  if (/auth/i.test(err.name || '')) return true
  if (err.status === 401 || err.statusCode === 401) return true
  if (err.code === 'UNAUTHORIZED' || err.code === 'AUTH_REQUIRED') return true
  const orig = err.details?.originalError || err.cause || err.originalError
  if (orig && isAuthError(orig)) return true
  const msg = extractRawMessage(err)
  return /401|unauthorized|authorization header|not authenticated|sign in|login required/i.test(msg)
}

function extractRawMessage(err) {
  if (!err) return ''
  if (typeof err.message === 'string') return err.message
  if (typeof err.message === 'object') return JSON.stringify(err.message)
  return String(err)
}

function extractMessage(err) {
  if (!err) return 'Something went wrong'
  const orig = err.details?.originalError || err.cause || err.originalError
  if (orig) {
    const m = extractMessage(orig)
    if (m && m !== 'Something went wrong') return m
  }
  const raw = extractRawMessage(err)
  const stripped = raw.replace(/^(Text|Image|Database|Storage|Request)\s+(generation|query|upload)?\s*failed:\s*/i, '').trim()
  if (stripped && stripped !== '[object Object]') return stripped
  if (err.code && typeof err.code === 'string' && err.code !== '[object Object]') return err.code
  return 'Request failed'
}

async function safeCall(blink, fn, statusEl) {
  try {
    return await fn()
  } catch (err) {
    console.error('[Blink]', err)
    if (isAuthError(err)) {
      if (statusEl) renderSignInPrompt(statusEl, blink)
    } else if (statusEl) {
      statusEl.innerHTML = `<p class="blink-error">${escapeHtml(extractMessage(err))}</p>`
    }
    return null
  }
}

function escapeHtml(str) {
  const d = document.createElement('div')
  d.textContent = str
  return d.innerHTML
}

// ─── Markdown renderer ───
// XSS-safe: escapeHtml() runs first on the full text.
// Regex replacements only inject known-safe HTML tags.
// Link URLs require https?:// and are additionally escaped.
// Code block content is re-escaped after capture to prevent injection.

// Unique placeholder prefix/suffix — survives escapeHtml unchanged (no special HTML chars)
const MD_PH = 'BLINKCODE'

function renderMarkdown(text) {
  if (!text) return ''

  // Extract fenced code blocks BEFORE escapeHtml to avoid double-escaping.
  // Store pre-escaped HTML; substitute safe placeholder that survives escapeHtml.
  const codeBlocks = []
  const withPlaceholders = text.replace(/```[\w]*\n?([\s\S]*?)```/g, (_, code) => {
    codeBlocks.push(`<pre class="blink-md-pre"><code>${escapeHtml(code.trim())}</code></pre>`)
    return `${MD_PH}${codeBlocks.length - 1}${MD_PH}`
  })

  // escapeHtml doesn't touch alphanumeric placeholder, so restoration is deterministic
  let html = escapeHtml(withPlaceholders)
  html = html.replace(new RegExp(`${MD_PH}(\\d+)${MD_PH}`, 'g'), (_, i) => codeBlocks[+i])

  // Inline code
  html = html.replace(/`([^`\n]+)`/g, '<code class="blink-md-code">$1</code>')

  // Bold
  html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
  html = html.replace(/__(.+?)__/g, '<strong>$1</strong>')

  // Italic
  html = html.replace(/(?<![*_])\*(?!\*)(.+?)(?<!\*)\*(?![*_])/g, '<em>$1</em>')
  html = html.replace(/(?<![*_])_(?!_)(.+?)(?<!_)_(?![*_])/g, '<em>$1</em>')

  // Headings
  html = html.replace(/^### (.+)$/gm, '<h3 class="blink-md-h3">$1</h3>')
  html = html.replace(/^## (.+)$/gm, '<h2 class="blink-md-h2">$1</h2>')
  html = html.replace(/^# (.+)$/gm, '<h1 class="blink-md-h1">$1</h1>')

  // Links — escape URL to prevent attribute injection
  html = html.replace(/\[([^\]]+)\]\((https?:\/\/[^)]+)\)/g, (_, linkText, url) =>
    `<a href="${escapeHtml(url)}" target="_blank" rel="noopener" class="blink-md-link">${linkText}</a>`)

  // Bullet lists
  html = html.replace(/^[-*] (.+)$/gm, '<li class="blink-md-li">$1</li>')
  html = html.replace(/(<li[^>]*>.*<\/li>\n?)+/g, s => `<ul class="blink-md-ul">${s}</ul>`)

  // Numbered lists — wrap in <ol>
  html = html.replace(/^\d+\. (.+)$/gm, '<oli class="blink-md-li">$1</oli>')
  html = html.replace(/(<oli[^>]*>.*<\/oli>\n?)+/g, s =>
    `<ol class="blink-md-ol">${s.replace(/oli/g, 'li')}</ol>`)

  // Line breaks
  html = html.replace(/\n\n+/g, '<br><br>')
  html = html.replace(/\n/g, '<br>')

  return html
}

function appendMessage(container, role, text) {
  const div = document.createElement('div')
  div.className = `blink-chat-msg blink-chat-msg-${role}`
  div.textContent = text
  container.appendChild(div)
  container.scrollTop = container.scrollHeight
  return div
}

function showPanel(panel) { panel.style.display = 'flex' }
function hidePanel(panel) { panel.style.display = 'none' }
function isPanelVisible(panel) {
  return !!panel && getComputedStyle(panel).display !== 'none'
}

// ─── Auth Widget ───

function mountAuthWidget(el, blink) {
  const label   = el.dataset.label   || 'Sign in with Blink'
  const variant = el.dataset.variant || 'button'

  const getUser = () => {
    // 1. Try SDK auth state (most up-to-date, has displayName + photoURL)
    if (typeof blink.auth?.getUser === 'function') {
      const u = blink.auth.getUser()
      if (u) return u
    }
    // 2. Try localStorage token cache
    try {
      const raw = localStorage.getItem(`blink_tokens_${config.projectId}`)
      if (raw) {
        const tok = JSON.parse(raw)
        if (tok?.user) return tok.user
      }
    } catch {}
    // 3. Decode JWT payload as last resort
    const token = typeof blink.auth?.getToken === 'function' ? blink.auth.getToken() : null
    if (!token) return null
    try { return JSON.parse(atob(token.split('.')[1])) } catch { return null }
  }

  const render = () => {
    if (hasAuth()) {
      const user = getUser()
      // Cover Firebase (displayName/photoURL), GitHub (name/avatar_url), Google (name/picture)
      const name  = user?.displayName || user?.name || user?.login
                    || user?.email?.split('@')[0] || 'You'
      const email = user?.email || ''
      const avatar = user?.photoURL || user?.picture || user?.avatar_url || ''

      if (variant === 'card') {
        el.innerHTML = `
          <div class="blink-auth-card blink-auth-card--signed">
            <div class="blink-auth-card__avatar">
              ${avatar
                ? `<img src="${escapeHtml(avatar)}" alt="${escapeHtml(name)}" style="width:40px;height:40px;border-radius:50%;object-fit:cover">`
                : `<span class="blink-auth-avatar-initials">${escapeHtml(name[0]?.toUpperCase() || '?')}</span>`}
              <span class="blink-auth-online-dot"></span>
            </div>
            <div class="blink-auth-card__info">
              <span class="blink-auth-card__name">${escapeHtml(name)}</span>
              ${email ? `<span class="blink-auth-card__email">${escapeHtml(email)}</span>` : ''}
            </div>
            <button class="blink-auth-logout-btn" type="button">Sign out</button>
          </div>`
      } else {
        el.innerHTML = `
          <div class="blink-auth-status">
            ${avatar
              ? `<img src="${escapeHtml(avatar)}" alt="${escapeHtml(name)}" style="width:28px;height:28px;border-radius:50%;object-fit:cover;flex-shrink:0">`
              : `<span style="width:28px;height:28px;border-radius:50%;background:var(--bw-accent,#6366f1);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0">${escapeHtml(name[0]?.toUpperCase()||'?')}</span>`}
            <span class="blink-auth-badge">
              <span class="blink-auth-badge__dot"></span>
              ${escapeHtml(name)}
            </span>
            <button class="blink-auth-logout-btn" type="button">Sign out</button>
          </div>`
      }
      el.querySelector('.blink-auth-logout-btn').onclick = () => {
        if (typeof blink.auth?.logout === 'function') blink.auth.logout()
        try { localStorage.removeItem(`blink_tokens_${config.projectId}`) } catch {}
        location.reload()
      }
    } else {
      if (variant === 'minimal') {
        el.innerHTML = `
          <a href="#" class="blink-auth-link" role="button">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
            ${escapeHtml(label)}
          </a>`
        el.querySelector('.blink-auth-link').onclick = (e) => { e.preventDefault(); triggerLogin(blink) }

      } else if (variant === 'card') {
        el.innerHTML = `
          <div class="blink-auth-card">
            <div class="blink-auth-card__icon">
              <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
            </div>
            <div class="blink-auth-card__info">
              <span class="blink-auth-card__name">Sign in to unlock AI features</span>
              <span class="blink-auth-card__email">Powered by Blink Auth · OAuth via Google &amp; GitHub</span>
            </div>
            <button class="blink-auth-login-btn blink-auth-login-btn--card" type="button">${escapeHtml(label)}</button>
          </div>`
        el.querySelector('.blink-auth-login-btn').onclick = () => triggerLogin(blink)

      } else {
        // default: button
        el.innerHTML = `<button class="blink-auth-login-btn" type="button">${escapeHtml(label)}</button>`
        el.querySelector('.blink-auth-login-btn').onclick = () => triggerLogin(blink)
      }
    }
  }

  render()
  if (typeof blink.auth?.onAuthStateChanged === 'function') {
    blink.auth.onAuthStateChanged(() => render())
  }
}

// ─── Chat Widget ───

const MAX_HISTORY = 40  // Keep last 40 messages (~20 turns) to avoid context overflow

function mountChatWidget(el, blink) {
  const collection   = el.dataset.collection
  const title        = el.dataset.title || 'Ask AI'
  const placeholder  = el.dataset.placeholder || 'Ask me anything...'
  const position     = el.dataset.position || 'inline'
  // Model priority: block data-model → global default from plugin config → sensible default
  const blockModel   = el.dataset.model || ''
  const defaultModel = config.defaultChatModel || 'google/gemini-2.0-flash-lite'
  const isFloating   = position === 'bottom-right' || position === 'bottom-left'

  el.innerHTML = `
    ${isFloating ? `<button class="blink-chat-toggle${position === 'bottom-left' ? ' blink-chat-toggle-left' : ''}" aria-label="Open chat" type="button">
      <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m3 21 1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"/></svg>
    </button>` : ''}
    <div class="blink-chat-panel ${isFloating ? 'blink-chat-floating blink-chat-' + position : 'blink-chat-inline'}" style="${isFloating ? 'display:none' : ''}">
      <div class="blink-chat-header">
        <div class="blink-chat-header-top">
          <div class="blink-chat-avatar">✦</div>
          <div class="blink-chat-header-info">
            <div class="blink-chat-title">${escapeHtml(title)}</div>
            <div class="blink-chat-status">Online · Replies in seconds</div>
          </div>
          ${isFloating ? '<button class="blink-chat-close" aria-label="Close" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>' : ''}
        </div>
      </div>
      <div class="blink-chat-messages">
        <div class="blink-chat-welcome">
          <div class="blink-chat-welcome-emoji">👋</div>
          <div class="blink-chat-welcome-text">Hey there!</div>
          <div class="blink-chat-welcome-sub">${escapeHtml(placeholder)}</div>
        </div>
      </div>
      <form class="blink-chat-form">
        <input type="text" class="blink-chat-input" placeholder="Type a message…" autocomplete="off" />
        <button type="submit" class="blink-chat-send" aria-label="Send">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
        </button>
      </form>
    </div>
  `

  const toggle = el.querySelector('.blink-chat-toggle')
  const panel = el.querySelector('.blink-chat-panel')
  const close = el.querySelector('.blink-chat-close')
  const form = el.querySelector('.blink-chat-form')
  const input = el.querySelector('.blink-chat-input')
  const messages = el.querySelector('.blink-chat-messages')

  if (toggle) toggle.onclick = () => isPanelVisible(panel) ? hidePanel(panel) : (showPanel(panel), input.focus())
  if (close) close.onclick = (e) => { e.stopPropagation(); hidePanel(panel) }

  const history = []
  let isSubmitting = false  // Guard against concurrent submissions

  form.onsubmit = async (e) => {
    e.preventDefault()
    if (isSubmitting) return
    const text = input.value.trim()
    if (!text) return

    isSubmitting = true
    // Remove welcome state on first message
    const welcome = messages.querySelector('.blink-chat-welcome')
    if (welcome) welcome.remove()
    appendMessage(messages, 'user', text)
    input.value = ''
    input.disabled = true

    // Check auth BEFORE calling API — no mystery errors
    if (!hasAuth()) {
      const promptEl = appendMessage(messages, 'assistant', '')
      renderSignInPrompt(promptEl, blink, 'Sign in to chat with AI')
      // Don't clear history — user may be mid-conversation and just needs to sign in
      input.disabled = false
      isSubmitting = false
      return
    }

    const responseEl = appendMessage(messages, 'assistant', '')
    // Show "Thinking…" shimmer while waiting for the first streaming chunk
    responseEl.innerHTML = '<span class="blink-thinking-text">Thinking…</span>'
    history.push({ role: 'user', content: text })

    // Trim history to avoid context overflow
    if (history.length > MAX_HISTORY) history.splice(0, history.length - MAX_HISTORY)

    // Fetch RAG context + collection-level model (if admin configured one)
    let system = 'You are a helpful assistant for this website. Be concise and helpful. Use markdown formatting where helpful.'
    let collectionModel = ''
    if (collection) {
      const ragRes = await fetch(`/wp-json/blink/v1/rag/${encodeURIComponent(collection)}`).catch(() => null)
      if (ragRes && ragRes.ok) {
        const ragData = await ragRes.json().catch(() => ({}))
        if (ragData.context) {
          system = `You are a helpful assistant. Answer using ONLY the knowledge base below. If the answer is not there, say so. Use markdown where helpful.\n\n--- KNOWLEDGE BASE ---\n${ragData.context}\n---`
        }
        // Admin can set a model per collection — use it if present
        if (ragData.model) collectionModel = ragData.model
      }
    }
    // Final model resolution: block attribute → collection config → global setting → default
    const model = blockModel || collectionModel || defaultModel

    let accumulated = ''
    let streaming = false
    let streamDone = false
    let scrollRaf = null

    const scheduleScroll = () => {
      if (scrollRaf) return
      scrollRaf = requestAnimationFrame(() => {
        messages.scrollTop = messages.scrollHeight
        scrollRaf = null
      })
    }

    try {
      if (typeof blink.ai?.streamText !== 'function') throw new Error('streamText not available')

      const messagesWithSystem = [
        { role: 'system', content: system },
        ...history,
      ]

      const result = await blink.ai.streamText(
        { model, messages: messagesWithSystem },
        (chunk) => {
          if (streamDone) return  // Guard against late chunks after promise resolved
          accumulated += chunk
          if (!streaming) {
            streaming = true
            // First chunk received — clear the "Thinking…" shimmer and start streaming
            responseEl.innerHTML = ''
            responseEl.classList.add('blink-streaming')
          }
          // Render markdown on every chunk — renderMarkdown handles partial tags gracefully
          responseEl.innerHTML = renderMarkdown(accumulated)
          scheduleScroll()
        }
      )

      streamDone = true
      responseEl.classList.remove('blink-streaming')
      const finalText = result?.text || accumulated
      if (finalText) {
        responseEl.innerHTML = renderMarkdown(finalText)
        history.push({ role: 'assistant', content: finalText })
      } else {
        // No text at all — remove empty bubble and user message from history
        responseEl.remove()
        if (history.length && history[history.length - 1].role === 'user') history.pop()
      }

    } catch (err) {
      streamDone = true
      console.error('[Blink]', err)
      responseEl.classList.remove('blink-streaming')
      // Remove user message from history on error (will not be in context next turn)
      if (history.length && history[history.length - 1].role === 'user') history.pop()

      if (isAuthError(err)) {
        renderSignInPrompt(responseEl, blink, 'Sign in to chat with AI')
      } else if (!streaming) {
        responseEl.innerHTML = `<p class="blink-error">${escapeHtml(extractMessage(err))}</p>`
      } else {
        // Partial stream — keep what arrived
        responseEl.innerHTML = renderMarkdown(accumulated)
        history.push({ role: 'assistant', content: accumulated })
      }
    }

    messages.scrollTop = messages.scrollHeight
    input.disabled = false
    if (isPanelVisible(panel)) input.focus()
    isSubmitting = false
  }
}

// ─── Image Gen Widget ───

const MAX_UPLOAD_IMAGES = 4
const IMG_TABLE = 'user_images'
const GALLERY_LS_KEY = `blink_gallery_${config.projectId || 'demo'}`

/** localStorage gallery helpers — reliable primary store for the demo */
function lsGalleryLoad() {
  try { return JSON.parse(localStorage.getItem(GALLERY_LS_KEY) || '[]') } catch { return [] }
}
function lsGallerySave(record) {
  const list = lsGalleryLoad()
  list.unshift(record)
  try { localStorage.setItem(GALLERY_LS_KEY, JSON.stringify(list.slice(0, 100))) } catch {}
}
function lsGalleryDelete(id) {
  try { localStorage.setItem(GALLERY_LS_KEY, JSON.stringify(lsGalleryLoad().filter(r => r.id !== id))) } catch {}
}

/** Read a File as a base64 data URL */
function fileToDataUrl(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(reader.result)
    reader.onerror = reject
    reader.readAsDataURL(file)
  })
}

/** Extract URL from generateImage / modifyImage response */
function extractImageUrl(result) {
  return result?.data?.[0]?.url || result?.url || result?.imageUrl || null
}

/** Download a cross-origin image by fetching as blob first */
async function downloadImage(url, filename) {
  const btn = event?.currentTarget
  if (btn) { btn.style.opacity = '.5'; btn.style.pointerEvents = 'none' }
  const blob = await fetch(url).then(r => r.blob())
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = filename || 'blink-image.jpg'
  document.body.appendChild(a)
  a.click()
  setTimeout(() => { URL.revokeObjectURL(a.href); a.remove() }, 1000)
  if (btn) { btn.style.opacity = ''; btn.style.pointerEvents = '' }
}

/** Get current user ID from JWT */
function getUserId(blink) {
  const token = typeof blink.auth?.getToken === 'function' ? blink.auth.getToken() : null
  if (!token) return null
  try {
    const p = JSON.parse(atob(token.split('.')[1]))
    return p.sub || p.user_id || p.uid || null
  } catch { return null }
}

/** Ensure user_images table exists via PHP AJAX endpoint */
async function ensureImageTable() {
  if (!config.provisionAjax || !config.provisionNonce) return
  await fetch(config.provisionAjax, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      action: 'blink_ensure_table',
      nonce:  config.provisionNonce,
      table:  IMG_TABLE,
      fields: JSON.stringify([
        { name: 'url' }, { name: 'storage_path' },
        { name: 'prompt' }, { name: 'mode' },
      ]),
    }),
  }).catch(() => {})
}

/** Upload result image to Blink Storage + save DB record */
async function saveImageRecord(blink, externalUrl, prompt, mode) {
  const userId = getUserId(blink)
  if (!userId) return null

  let stableUrl = externalUrl
  let storagePath = ''
  try {
    const resp = await fetch(externalUrl)
    const blob = await resp.blob()
    const ext = blob.type.includes('png') ? 'png' : 'jpg'
    storagePath = `user-photos/${userId}/${Date.now()}.${ext}`
    const { publicUrl } = await blink.storage.upload(
      new File([blob], `image.${ext}`, { type: blob.type }), storagePath
    )
    stableUrl = publicUrl
  } catch { storagePath = '' }

  const record = {
    id: `img_${Math.random().toString(36).slice(2, 10)}`,
    user_id: userId, url: stableUrl, storage_path: storagePath,
    prompt, mode, created_at: new Date().toISOString(),
  }
  try {
    await blink.db[IMG_TABLE].create(record)
  } catch (e) {
    // Table missing → provision then retry
    if (String(e).includes('no such table') || String(e).includes('404') || String(e).includes('not found')) {
      await ensureImageTable()
      await blink.db[IMG_TABLE].create(record) // let it throw if still fails
    } else {
      throw e // re-throw non-table errors so _pendingSaves can capture failures
    }
  }
  return record
}

/** Render generated image(s) with download button; save to localStorage immediately */
async function renderAndSaveImages(output, result, prompt, blink, mode) {
  const items = result?.data?.filter(d => d.url) || []
  if (result && !items.length) {
    const url = extractImageUrl(result)
    if (url) items.push({ url })
  }
  if (!items.length) {
    output.innerHTML = `<p class="blink-error">Image generated but URL not found</p>`
    return
  }
  output.innerHTML = items.map(img => `
    <div class="blink-img-result">
      <img src="${escapeHtml(img.url)}" alt="${escapeHtml(prompt)}" class="blink-generated-image" />
      <div class="blink-img-result-actions">
        <button class="blink-img-dl-btn" data-url="${escapeHtml(img.url)}" title="Download">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
          Download
        </button>
      </div>
    </div>`).join('')

  output.querySelectorAll('.blink-img-dl-btn').forEach(btn => {
    btn.onclick = () => downloadImage(btn.dataset.url, `blink-${Date.now()}.jpg`)
  })

  // Save to localStorage IMMEDIATELY — always works, no auth/DB dependency
  items.forEach(img => {
    const record = {
      id: `img_${Math.random().toString(36).slice(2, 10)}`,
      url: img.url, prompt, mode,
      created_at: new Date().toISOString(),
    }
    lsGallerySave(record)

    // Also try Blink DB in the background (best-effort for cross-device persistence)
    if (hasAuth()) {
      saveImageRecord(blink, img.url, prompt, mode).catch(() => {})
    }
  })
}

/** Load and render the user's image gallery */
async function renderGallery(galleryEl, blink) {
  galleryEl.innerHTML = '<p class="blink-loading">Loading gallery...</p>'

  // Primary source: localStorage (always available, instant)
  const lsRecords = lsGalleryLoad()

  // Secondary: try Blink DB (best-effort, may not work without proper auth/table)
  let dbRecords = []
  try {
    const all = await blink.db[IMG_TABLE].list({ limit: 200 })
    const rows = Array.isArray(all) ? all : (all?.data || [])
    dbRecords = rows
  } catch { /* DB unavailable — localStorage is enough */ }

  // Merge: localStorage + DB, deduplicate by id, sort newest first
  const seen = new Set()
  const records = [...lsRecords, ...dbRecords].filter(r => {
    if (!r?.url || seen.has(r.id)) return false
    seen.add(r.id)
    return true
  }).sort((a, b) => (b.created_at || '').localeCompare(a.created_at || ''))

  if (!records.length) {
    galleryEl.innerHTML = '<p class="blink-muted" style="text-align:center;padding:32px;color:#71717a;font-size:13px">No images yet — generate some!</p>'
    return
  }

  const dlSvg = `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>`
  const trashSvg = `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>`

  galleryEl.innerHTML = `<div class="blink-gallery-grid">${records.map(r => `
    <div class="blink-gallery-item" data-id="${escapeHtml(r.id)}" data-path="${escapeHtml(r.storage_path || '')}">
      <img src="${escapeHtml(r.url)}" alt="${escapeHtml(r.prompt || '')}" loading="lazy" />
      <div class="blink-gallery-overlay">
        <p class="blink-gallery-prompt">${escapeHtml((r.prompt || '').slice(0, 72))}</p>
        <div class="blink-gallery-btns">
          <button class="blink-gallery-btn blink-gallery-dl" data-url="${escapeHtml(r.url)}" title="Download">${dlSvg}</button>
          <button class="blink-gallery-btn blink-gallery-del" title="Delete">${trashSvg}</button>
        </div>
      </div>
    </div>`).join('')}</div>`

  galleryEl.querySelectorAll('.blink-gallery-dl').forEach(btn => {
    btn.onclick = () => downloadImage(btn.dataset.url, `blink-${Date.now()}.jpg`)
  })

  galleryEl.querySelectorAll('.blink-gallery-del').forEach(btn => {
    btn.onclick = async () => {
      const item = btn.closest('.blink-gallery-item')
      const id = item.dataset.id
      const path = item.dataset.path
      btn.disabled = true
      item.style.opacity = '.4'
      // Always remove from localStorage
      lsGalleryDelete(id)
      // Best-effort DB + storage cleanup
      blink.db[IMG_TABLE].delete(id).catch(() => {})
      if (path) blink.storage.delete(path).catch(() => {})
      item.remove()
      if (!galleryEl.querySelector('.blink-gallery-item'))
        galleryEl.innerHTML = '<p class="blink-muted" style="text-align:center;padding:32px;color:#71717a;font-size:13px">No images yet — generate some!</p>'
    }
  })
}

async function mountImageGenWidget(el, blink) {
  const handle = el.dataset.handle || 'default'

  let cfg = { placeholder: 'Describe the image you want...', model: 'fal-ai/nano-banana', style_presets: [] }
  const cfgRes = await fetch(`/wp-json/blink/v1/image-gen/${encodeURIComponent(handle)}`).catch(() => null)
  if (cfgRes && cfgRes.ok) Object.assign(cfg, await cfgRes.json().catch(() => ({})))

  const placeholder = el.dataset.placeholder || cfg.placeholder
  const presetsHtml = cfg.style_presets.length
    ? `<div class="blink-image-presets">${cfg.style_presets.map(p =>
        `<button type="button" class="blink-preset-btn" data-suffix="${escapeHtml(p.suffix)}">${escapeHtml(p.label)}</button>`
      ).join('')}</div>`
    : ''

  el.innerHTML = `
    <div class="blink-image-gen-panel">
      <!-- Mode tabs -->
      <div class="blink-img-tabs">
        <button type="button" class="blink-img-tab active" data-mode="create">Create</button>
        <button type="button" class="blink-img-tab" data-mode="edit">Edit Photos</button>
        <button type="button" class="blink-img-tab" data-mode="gallery">My Gallery</button>
      </div>

      <!-- Create mode -->
      <div class="blink-img-pane" data-pane="create">
        ${presetsHtml}
        <form class="blink-image-gen-form">
          <input type="text" class="blink-image-gen-input" placeholder="${escapeHtml(placeholder)}" autocomplete="off" />
          <button type="submit" class="blink-image-gen-submit">
            Generate
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
          </button>
        </form>
      </div>

      <!-- Edit Photos mode -->
      <div class="blink-img-pane blink-img-pane--hidden" data-pane="edit">
        <div class="blink-upload-zone" tabindex="0" role="button" aria-label="Upload photos">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
          <p>Drop photos here or <span class="blink-upload-link">browse</span></p>
          <p class="blink-upload-hint">Up to ${MAX_UPLOAD_IMAGES} photos · JPG, PNG, WebP</p>
          <input type="file" class="blink-upload-input" accept="image/jpeg,image/png,image/webp,image/gif" multiple style="display:none" />
        </div>
        <div class="blink-upload-previews"></div>
        <form class="blink-edit-form">
          <input type="text" class="blink-image-gen-input" placeholder="Describe the changes: add studio lighting, remove background..." autocomplete="off" />
          <button type="submit" class="blink-image-gen-submit" disabled>
            Apply
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
          </button>
        </form>
      </div>

      <!-- Gallery mode -->
      <div class="blink-img-pane blink-img-pane--hidden" data-pane="gallery">
        <div class="blink-gallery-container"></div>
      </div>

      <div class="blink-image-gen-output"></div>
    </div>
  `

  const output = el.querySelector('.blink-image-gen-output')

  // ── Tab switching ──
  el.querySelectorAll('.blink-img-tab').forEach(tab => {
    tab.onclick = () => {
      el.querySelectorAll('.blink-img-tab').forEach(t => t.classList.remove('active'))
      tab.classList.add('active')
      const mode = tab.dataset.mode
      el.querySelectorAll('.blink-img-pane').forEach(p =>
        p.classList.toggle('blink-img-pane--hidden', p.dataset.pane !== mode))
      output.innerHTML = ''
      if (mode === 'gallery') {
        renderGallery(el.querySelector('.blink-gallery-container'), blink)
      }
    }
  })

  // ── Preset buttons (Create mode) ──
  el.querySelectorAll('.blink-preset-btn').forEach(btn => {
    btn.onclick = () => {
      const input = el.querySelector('[data-pane="create"] .blink-image-gen-input')
      const base = input.value.replace(/,\s*[^,]*(photorealistic|illustration|painting|vector)[^,]*/gi, '').trim()
      input.value = base ? `${base}${btn.dataset.suffix}` : btn.dataset.suffix.replace(/^,\s*/, '')
      el.querySelectorAll('.blink-preset-btn').forEach(b => b.classList.remove('active'))
      btn.classList.add('active')
      input.focus()
    }
  })

  // ── Create mode submit ──
  const createForm = el.querySelector('[data-pane="create"] form')
  createForm.onsubmit = async (e) => {
    e.preventDefault()
    const input = createForm.querySelector('.blink-image-gen-input')
    const prompt = input.value.trim()
    if (!prompt) return
    if (!hasAuth()) { renderSignInPrompt(output, blink, 'Sign in to generate images'); return }

    const getBtn = () => el.querySelector('[data-pane="create"] .blink-image-gen-submit')
    getBtn().disabled = true
    getBtn().textContent = 'Generating...'
    output.innerHTML = '<p class="blink-loading">Creating your image...</p>'

    const result = await safeCall(blink, () => blink.ai.generateImage({ prompt }), output)
    if (result) await renderAndSaveImages(output, result, prompt, blink, 'create')

    const btn = el.querySelector('[data-pane="create"] .blink-image-gen-submit')
    if (btn) { btn.disabled = false; btn.textContent = 'Generate' }
  }

  // ── Edit mode: upload handling ──
  const uploadedFiles = []  // Array of { file, dataUrl }
  const zone = el.querySelector('.blink-upload-zone')
  const fileInput = el.querySelector('.blink-upload-input')
  const previews = el.querySelector('.blink-upload-previews')
  const editForm = el.querySelector('.blink-edit-form')
  const editSubmit = editForm.querySelector('.blink-image-gen-submit')

  const updateEditSubmit = () => {
    editSubmit.disabled = uploadedFiles.length === 0
  }

  const renderPreviews = () => {
    previews.innerHTML = uploadedFiles.map((f, i) => `
      <div class="blink-preview-item">
        <img src="${f.dataUrl}" alt="Upload ${i + 1}" class="blink-preview-thumb" />
        <button type="button" class="blink-preview-remove" data-index="${i}" aria-label="Remove">×</button>
      </div>`).join('')
    previews.querySelectorAll('.blink-preview-remove').forEach(btn => {
      btn.onclick = () => {
        uploadedFiles.splice(+btn.dataset.index, 1)
        renderPreviews()
        updateEditSubmit()
        if (uploadedFiles.length < MAX_UPLOAD_IMAGES) zone.style.display = ''
      }
    })
    updateEditSubmit()
  }

  const addFiles = async (files) => {
    const allowed = Array.from(files).slice(0, MAX_UPLOAD_IMAGES - uploadedFiles.length)
    for (const file of allowed) {
      if (!file.type.startsWith('image/')) continue
      const dataUrl = await fileToDataUrl(file)
      uploadedFiles.push({ file, dataUrl })
    }
    renderPreviews()
    if (uploadedFiles.length >= MAX_UPLOAD_IMAGES) zone.style.display = 'none'
  }

  // Click to open file picker
  zone.onclick = () => fileInput.click()
  zone.onkeydown = (e) => { if (e.key === 'Enter' || e.key === ' ') fileInput.click() }
  el.querySelector('.blink-upload-link').onclick = (e) => { e.stopPropagation(); fileInput.click() }

  fileInput.onchange = (e) => addFiles(e.target.files)

  // Drag and drop
  zone.ondragover = (e) => { e.preventDefault(); zone.classList.add('blink-upload-dragover') }
  zone.ondragleave = () => zone.classList.remove('blink-upload-dragover')
  zone.ondrop = (e) => {
    e.preventDefault()
    zone.classList.remove('blink-upload-dragover')
    addFiles(e.dataTransfer.files)
  }

  // ── Edit mode submit ──
  editForm.onsubmit = async (e) => {
    e.preventDefault()
    const input = editForm.querySelector('.blink-image-gen-input')
    const prompt = input.value.trim()
    if (!prompt || !uploadedFiles.length) return
    if (!hasAuth()) { renderSignInPrompt(output, blink, 'Sign in to edit photos'); return }

    editSubmit.disabled = true
    editSubmit.textContent = 'Uploading...'
    output.innerHTML = '<p class="blink-loading">Uploading photos...</p>'

    // blink-apis requires HTTPS URLs — upload files to Blink Storage first
    let images
    try {
      const stamp = Date.now()
      images = await Promise.all(uploadedFiles.map(async (f, i) => {
        const ext = f.file.name.split('.').pop() || 'jpg'
        const path = `photo-edits/${stamp}-${i}.${ext}`
        const { publicUrl } = await blink.storage.upload(f.file, path)
        return publicUrl
      }))
    } catch (err) {
      console.error('[Blink] Storage upload failed:', err)
      output.innerHTML = isAuthError(err)
        ? ''
        : `<p class="blink-error">Upload failed: ${escapeHtml(extractMessage(err))}</p>`
      if (isAuthError(err)) renderSignInPrompt(output, blink, 'Sign in to edit photos')
      const btn = el.querySelector('.blink-edit-form .blink-image-gen-submit')
      if (btn) { btn.disabled = false; btn.textContent = 'Edit' }
      return
    }

    editSubmit.textContent = 'Editing...'
    output.innerHTML = '<p class="blink-loading">Editing your photos...</p>'

    const result = await safeCall(blink,
      () => blink.ai.modifyImage({ images, prompt }),
      output)

    if (result) await renderAndSaveImages(output, result, prompt, blink, 'edit')

    const btn = el.querySelector('.blink-edit-form .blink-image-gen-submit')
    if (btn) { btn.disabled = uploadedFiles.length === 0; btn.textContent = 'Edit' }
  }
}

// ─── Realtime Widget ───

async function mountRealtimeWidget(el, blink) {
  const channelName  = el.dataset.channel || 'public'
  const title        = el.dataset.title || 'Live Chat'
  const placeholder  = el.dataset.placeholder || 'Say something...'
  const showPresence = el.dataset.presence !== 'false'
  const uid          = ++_rtWidgetCounter

  if (!blink.realtime?.channel) {
    el.innerHTML = '<p class="blink-error">Realtime not available in this SDK version.</p>'
    return
  }

  el.innerHTML = `
    <div class="blink-realtime-panel">
      <div class="blink-realtime-header">
        <div class="blink-realtime-header-left">
          <div class="blink-realtime-icon">⚡</div>
          <div>
            <div class="blink-realtime-title">${escapeHtml(title)}</div>
            <div class="blink-realtime-status" id="blink-rt-status-${uid}">
              <span class="blink-rt-dot"></span>Connecting...
            </div>
          </div>
        </div>
        ${showPresence ? `<div class="blink-realtime-presence" id="blink-rt-presence-${uid}"></div>` : ''}
      </div>
      <div class="blink-realtime-messages" id="blink-rt-msgs-${uid}">
        <div class="blink-rt-empty">Connecting to channel…</div>
      </div>
      <form class="blink-realtime-form" id="blink-rt-form-${uid}">
        <input type="text" class="blink-realtime-input" placeholder="${escapeHtml(placeholder)}" autocomplete="off" />
        <button type="submit" class="blink-realtime-send" aria-label="Send">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
        </button>
      </form>
    </div>
  `

  const statusEl   = el.querySelector(`#blink-rt-status-${uid}`)
  const presenceEl = el.querySelector(`#blink-rt-presence-${uid}`)
  const msgsEl     = el.querySelector(`#blink-rt-msgs-${uid}`)
  const form       = el.querySelector(`#blink-rt-form-${uid}`)
  const input      = form.querySelector('.blink-realtime-input')

  // Extract user ID from JWT without an extra API call
  let myUserId = null
  const token = typeof blink.auth?.getToken === 'function' ? blink.auth.getToken() : null
  if (token) {
    try {
      const payload = JSON.parse(atob(token.split('.')[1]))
      myUserId = payload.sub || payload.user_id || payload.uid || null
    } catch {}
  }

  const setStatus = (connected) => {
    statusEl.innerHTML = `<span class="blink-rt-dot${connected ? ' blink-rt-dot-live' : ''}"></span>${connected ? 'Live' : 'Reconnecting...'}`
  }

  const channel = blink.realtime.channel(channelName)

  await channel.subscribe({ userId: myUserId || undefined }).catch(() => null)
  setStatus(true)
  msgsEl.innerHTML = ''

  // Load message history
  const hist = await channel.getMessages({ limit: 30 }).catch(() => null)
  const pastMsgs = hist?.messages || []
  if (pastMsgs.length) {
    pastMsgs.forEach(msg => appendRtMessage(msgsEl, msg, myUserId))
    msgsEl.scrollTop = msgsEl.scrollHeight
  } else {
    msgsEl.innerHTML = '<div class="blink-rt-empty">No messages yet. Be the first to say something!</div>'
  }

  // Listen for new messages
  channel.onMessage(msg => {
    const empty = msgsEl.querySelector('.blink-rt-empty')
    if (empty) empty.remove()
    appendRtMessage(msgsEl, msg, myUserId)
    msgsEl.scrollTop = msgsEl.scrollHeight
  })

  // Presence
  if (showPresence && presenceEl) {
    const updatePresence = (users) => {
      const count = Array.isArray(users) ? users.length : (users?.users?.length || 0)
      presenceEl.textContent = count > 0 ? `${count} online` : ''
    }
    channel.onPresence(users => updatePresence(users))
    // getPresence() returns PresenceUser[] directly (not { users: [] })
    channel.getPresence().then(users => updatePresence(Array.isArray(users) ? users : [])).catch(() => {})
  }

  // Send message
  form.onsubmit = async (e) => {
    e.preventDefault()
    const text = input.value.trim()
    if (!text) return

    if (!hasAuth()) {
      renderSignInPrompt(el, blink, 'Sign in to send messages')
      return
    }

    const btn = form.querySelector('.blink-realtime-send')
    btn.disabled = true
    input.value = ''

    await channel.publish('message', { text }, { userId: myUserId || undefined }).catch(err => {
      if (isAuthError(err)) renderSignInPrompt(el, blink, 'Sign in to send messages')
    })

    btn.disabled = false
    input.focus()
  }
}

function appendRtMessage(container, msg, myUserId) {
  const text = msg?.data?.text || msg?.data?.message || ''
  if (!text) return
  const isMine = !!myUserId && msg?.userId === myUserId
  const ts = msg.timestamp ? new Date(msg.timestamp).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : ''
  const div = document.createElement('div')
  div.className = `blink-rt-msg${isMine ? ' blink-rt-msg-mine' : ''}`
  div.innerHTML = `<div class="blink-rt-msg-content">${escapeHtml(text)}</div>${ts ? `<div class="blink-rt-msg-time">${escapeHtml(ts)}</div>` : ''}`
  container.appendChild(div)
}

// ─── Form Widget ───

async function mountFormWidget(el, blink) {
  const handle = el.dataset.handle || 'contact'

  // Block attributes are the starting point
  let cfg = {
    table:           el.dataset.table   || handle,
    submit_text:     el.dataset.submit  || 'Submit',
    success_message: 'Sent successfully!',
    fields: (el.dataset.fields || 'name,email,message').split(',').map(f => ({
      name: f.trim(), label: f.trim().charAt(0).toUpperCase() + f.trim().slice(1),
      type: f.trim() === 'email' ? 'email' : f.trim() === 'message' ? 'textarea' : 'text',
      required: true, placeholder: '',
    }))
  }

  // Admin config provides richer data (fields, labels, etc.) but block attributes WIN for table name
  const blockTable = el.dataset.table  // preserve before potential override
  const cfgRes = await fetch(`/wp-json/blink/v1/forms/${encodeURIComponent(handle)}`).catch(() => null)
  if (cfgRes && cfgRes.ok) {
    const adminCfg = await cfgRes.json().catch(() => ({}))
    Object.assign(cfg, adminCfg)
    // Block's explicit data-table always wins over admin default
    if (blockTable) cfg.table = blockTable
  }

  // Guard: table name must be a non-empty string
  if (!cfg.table || typeof cfg.table !== 'string') cfg.table = handle || 'submissions'

  const fieldHtml = cfg.fields.map(f => {
    const req = f.required ? ' required' : ''
    const ph  = f.placeholder ? ` placeholder="${escapeHtml(f.placeholder)}"` : ''
    if (f.type === 'textarea')
      return `<label class="blink-form-label">${escapeHtml(f.label)}<textarea name="${escapeHtml(f.name)}" class="blink-form-textarea" rows="4"${ph}${req}></textarea></label>`
    return `<label class="blink-form-label">${escapeHtml(f.label)}<input type="${escapeHtml(f.type)}" name="${escapeHtml(f.name)}" class="blink-form-input"${ph}${req} /></label>`
  }).join('')

  el.innerHTML = `
    <form class="blink-form-panel">
      ${fieldHtml}
      <button type="submit" class="blink-form-submit">${escapeHtml(cfg.submit_text)}</button>
      <div class="blink-form-status"></div>
    </form>
  `

  const form   = el.querySelector('.blink-form-panel')
  const status = el.querySelector('.blink-form-status')

  form.onsubmit = async (e) => {
    e.preventDefault()
    const rawData = Object.fromEntries(new FormData(form))
    const btn  = el.querySelector('.blink-form-submit')
    btn.disabled = true
    btn.textContent = 'Sending...'

    let success = false

    // ── Path A: PHP proxy (preferred) ──────────────────────────────────────
    // Submits via WordPress server-side using the secret key as a service token.
    // This bypasses Blink's RLS entirely — no user_id column required, works
    // for both anonymous and authenticated users.
    if (config.provisionAjax && config.submitNonce) {
      const res = await fetch(config.provisionAjax, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
          action: 'blink_form_submit',
          nonce:  config.submitNonce,
          table:  cfg.table,
          fields: JSON.stringify(rawData),
        }),
      }).catch(() => null)

      if (res && res.ok) {
        const data = await res.json().catch(() => null)
        if (data?.success && !data.data?.fallback) {
          // Server handled the insert
          success = true
        } else if (data?.data?.fallback) {
          // No secret key on server — fall through to client-side path with pre-sanitized data
          const fallbackResult = await safeCall(blink, () => blink.db[cfg.table].create(data.data.data), status)
          if (fallbackResult) success = true
        } else {
          const errMsg = typeof data?.data === 'string' ? data.data : (data?.data?.error || 'Submission failed')
          status.innerHTML = `<p class="blink-error">${escapeHtml(errMsg)}</p>`
        }
      } else {
        // PHP endpoint unreachable — fall through to client-side
        const fallbackResult = await safeCall(blink, () => blink.db[cfg.table].create(rawData), status)
        if (fallbackResult) success = true
      }
    } else {
      // ── Path B: Direct SDK (no PHP proxy configured) ────────────────────
      const result = await safeCall(blink, () => blink.db[cfg.table].create(rawData), status)
      if (result) success = true
    }

    if (success) {
      // ── Success view: replace form with confirmation panel ──────────────
      form.reset()
      el.innerHTML = `
        <div class="blink-form-success-view">
          <div class="blink-form-success-icon">
            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
              <polyline points="22 4 12 14.01 9 11.01"/>
            </svg>
          </div>
          <h3 class="blink-form-success-title">Message sent!</h3>
          <p class="blink-form-success-msg">${escapeHtml(cfg.success_message)}</p>
          <button class="blink-form-success-reset" type="button">Send another message</button>
        </div>`

      el.querySelector('.blink-form-success-reset').onclick = () => {
        // Re-mount the form widget from scratch
        el.innerHTML = ''
        mountFormWidget(el, blink)
      }
      return
    }
    btn.disabled = false
    btn.textContent = cfg.submit_text
  }
}

// ─── Whiteboard Widget ───

async function mountWhiteboardWidget(el, blink) {
  const channelName = el.dataset.channel || 'whiteboard'
  const title       = el.dataset.title || 'Collaborative Whiteboard'
  const uid         = ++_rtWidgetCounter

  const startColor = WB_COLORS[Math.floor(Math.random() * WB_COLORS.length)]

  el.innerHTML = `
    <div class="blink-wb-panel">
      <div class="blink-wb-toolbar">
        <div class="blink-wb-toolbar-left">
          <span class="blink-wb-title">✏️ ${escapeHtml(title)}</span>
          <span class="blink-wb-presence" id="blink-wb-pres-${uid}"></span>
        </div>
        <div class="blink-wb-tools">
          <div class="blink-wb-colors" id="blink-wb-colors-${uid}">
            ${WB_COLORS.map(c => `<button type="button" class="blink-wb-clr${c === startColor ? ' active' : ''}" data-color="${escapeHtml(c)}" style="--clr:${escapeHtml(c)}" aria-label="${escapeHtml(c)}"></button>`).join('')}
          </div>
          <div class="blink-wb-sizes" id="blink-wb-sizes-${uid}">
            ${WB_SIZES.map((s, i) => `<button type="button" class="blink-wb-sz${i === 1 ? ' active' : ''}" data-size="${s}" aria-label="${s}px">
              <span class="blink-wb-sz-dot" style="width:${5+i*5}px;height:${5+i*5}px"></span>
            </button>`).join('')}
          </div>
          <button type="button" class="blink-wb-eraser-btn" id="blink-wb-eraser-${uid}" title="Eraser" aria-label="Eraser">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M20 20H7L3 16l13-13 4 4-3 3"/><path d="M6 17l4-4"/></svg>
          </button>
          <button type="button" class="blink-wb-clear-btn" id="blink-wb-clear-${uid}" title="Clear canvas" aria-label="Clear all">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
            Clear
          </button>
        </div>
      </div>
      <div class="blink-wb-canvas-wrap">
        <canvas id="blink-wb-cvs-${uid}" class="blink-wb-canvas" width="${WB_W}" height="${WB_H}"></canvas>
      </div>
    </div>
  `

  const canvas     = el.querySelector(`#blink-wb-cvs-${uid}`)
  const ctx        = canvas.getContext('2d')
  const presenceEl = el.querySelector(`#blink-wb-pres-${uid}`)

  let myColor = startColor
  let mySize  = WB_SIZES[1]
  let drawing = false
  let lastPt  = null
  let pending = []
  let lastTx  = 0

  // White background
  ctx.fillStyle = '#fff'
  ctx.fillRect(0, 0, WB_W, WB_H)

  // ── Coord helpers ──────────────────────────────────────────────────────
  const getCursor = (e) => {
    const r    = canvas.getBoundingClientRect()
    const src  = e.touches ? e.touches[0] : e
    return {
      x: ((src.clientX - r.left) / r.width)  * WB_W,
      y: ((src.clientY - r.top)  / r.height) * WB_H,
    }
  }
  const norm   = (p) => ({ x: p.x / WB_W, y: p.y / WB_H })
  const denorm = (p) => ({ x: p.x * WB_W, y: p.y * WB_H })

  // ── Rraw helpers ───────────────────────────────────────────────────────
  const applyCtx = (color, size) => {
    ctx.strokeStyle = color
    ctx.fillStyle   = color
    ctx.lineWidth   = size
    ctx.lineCap     = 'round'
    ctx.lineJoin    = 'round'
  }

  const drawDot = (p, color, size) => {
    applyCtx(color, size)
    ctx.beginPath()
    ctx.arc(p.x, p.y, size / 2, 0, Math.PI * 2)
    ctx.fill()
  }

  const drawSeg = (pts, color, size) => {
    if (!pts.length) return
    if (pts.length === 1) { drawDot(pts[0], color, size); return }
    applyCtx(color, size)
    ctx.beginPath()
    ctx.moveTo(pts[0].x, pts[0].y)
    for (let i = 1; i < pts.length; i++) ctx.lineTo(pts[i].x, pts[i].y)
    ctx.stroke()
  }

  const clearCanvas = () => {
    ctx.fillStyle = '#fff'
    ctx.fillRect(0, 0, WB_W, WB_H)
  }

  // ── Realtime ───────────────────────────────────────────────────────────
  if (!blink.realtime?.channel) {
    el.querySelector('.blink-wb-canvas-wrap').innerHTML = '<p class="blink-error">Realtime not available.</p>'
    return
  }

  // Session ID to avoid double-drawing our own strokes (server echoes back to sender)
  const mySession = Math.random().toString(36).slice(2, 10)

  const setStatus = (connected) => {
    const dot = el.querySelector(`#blink-wb-pres-${uid}`)
    if (dot) dot.dataset.status = connected ? 'live' : 'error'
  }

  const channel = blink.realtime.channel(channelName)

  // Subscribe — show visible error if it fails
  const subscribeErr = await channel.subscribe().then(() => null).catch(e => e)
  if (subscribeErr) {
    presenceEl.textContent = '⚠ Connection failed'
    presenceEl.style.background = 'rgba(239,68,68,.25)'
    presenceEl.style.color = '#fca5a5'
  }

  // Live messages — registered BEFORE history replay so nothing is missed
  channel.onMessage(msg => {
    // Skip our own strokes (server echoes back; we already drew them locally)
    if (msg.data?.session === mySession) return
    if (msg.type === 'stroke') drawSeg((msg.data.pts || []).map(denorm), msg.data.c, msg.data.s)
    else if (msg.type === 'clear') clearCanvas()
  })

  // HTTP history — getMessages() returns RealtimeMessage[] directly (not { messages: [] })
  const hist = await channel.getMessages({ limit: 200 }).catch(() => null)
  if (Array.isArray(hist) && hist.length) {
    hist.forEach(msg => {
      if (msg.type === 'stroke') drawSeg((msg.data.pts || []).map(denorm), msg.data.c, msg.data.s)
      else if (msg.type === 'clear') clearCanvas()
    })
  }

  // Presence — getPresence() returns PresenceUser[] directly (not { users: [] })
  const setPresence = (users) => {
    const arr = Array.isArray(users) ? users : []
    presenceEl.textContent = arr.length > 1 ? `${arr.length} drawing` : ''
  }
  channel.onPresence(users => setPresence(users))
  channel.getPresence().then(users => setPresence(users)).catch(() => {})

  // Publish stroke batch (throttled, includes session ID to skip own echo)
  const flushPts = (pts) => {
    if (!pts.length) return
    channel.publish('stroke', { pts: pts.map(norm), c: myColor, s: mySize, session: mySession }).catch(() => {})
  }

  // ── Mouse / Touch events ───────────────────────────────────────────────
  const onStart = (e) => {
    e.preventDefault()
    drawing = true
    lastPt  = getCursor(e)
    pending = [lastPt]
    drawDot(lastPt, myColor, mySize)
    lastTx = Date.now()
  }

  const onMove = (e) => {
    if (!drawing) return
    e.preventDefault()
    const p = getCursor(e)
    drawSeg([lastPt, p], myColor, mySize) // instant local draw
    pending.push(p)
    lastPt = p
    const now = Date.now()
    if (now - lastTx >= 30 && pending.length >= 2) {
      lastTx = now
      flushPts([...pending])
      pending = [pending[pending.length - 1]] // keep last for smooth continuation
    }
  }

  const onEnd = (e) => {
    if (!drawing) return
    e.preventDefault()
    drawing = false
    if (pending.length) flushPts([...pending])
    pending = []
  }

  canvas.addEventListener('mousedown',  onStart)
  canvas.addEventListener('mousemove',  onMove)
  canvas.addEventListener('mouseup',    onEnd)
  canvas.addEventListener('mouseleave', onEnd)
  canvas.addEventListener('touchstart', onStart, { passive: false })
  canvas.addEventListener('touchmove',  onMove,  { passive: false })
  canvas.addEventListener('touchend',   onEnd,   { passive: false })

  // ── Tool controls ──────────────────────────────────────────────────────
  el.querySelector(`#blink-wb-colors-${uid}`).onclick = (e) => {
    const btn = e.target.closest('.blink-wb-clr')
    if (!btn) return
    myColor = btn.dataset.color
    el.querySelectorAll('.blink-wb-clr').forEach(b => b.classList.remove('active'))
    btn.classList.add('active')
    el.querySelectorAll('.blink-wb-sz').forEach(b => b.classList.remove('active'))
    el.querySelectorAll('.blink-wb-sz')[WB_SIZES.indexOf(mySize) < 0 ? 1 : WB_SIZES.indexOf(mySize)]?.classList.add('active')
    el.querySelector(`#blink-wb-eraser-${uid}`)?.classList.remove('active')
  }

  el.querySelector(`#blink-wb-sizes-${uid}`).onclick = (e) => {
    const btn = e.target.closest('.blink-wb-sz')
    if (!btn) return
    mySize = parseInt(btn.dataset.size)
    el.querySelectorAll('.blink-wb-sz').forEach(b => b.classList.remove('active'))
    btn.classList.add('active')
  }

  el.querySelector(`#blink-wb-eraser-${uid}`).onclick = () => {
    myColor = '#ffffff'
    mySize  = 28
    el.querySelectorAll('.blink-wb-clr').forEach(b => b.classList.remove('active'))
    el.querySelectorAll('.blink-wb-sz').forEach(b => b.classList.remove('active'))
    el.querySelector(`#blink-wb-eraser-${uid}`).classList.add('active')
  }

  el.querySelector(`#blink-wb-clear-${uid}`).onclick = () => {
    if (!confirm('Clear the whiteboard for everyone?')) return
    clearCanvas()
    channel.publish('clear', {}).catch(() => {})
  }
}
