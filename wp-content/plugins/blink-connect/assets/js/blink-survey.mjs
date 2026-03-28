/**
 * Blink Survey — Typeform-style player
 * Loads config from REST, renders one question per slide, scroll-snaps.
 */

const configEl = document.getElementById('blink-config')
if (!configEl) throw new Error('[Blink Survey] Missing blink-config')
const CONFIG = JSON.parse(configEl.textContent)

const AJAX_URL     = CONFIG.provisionAjax || '/wp-admin/admin-ajax.php'
const SUBMIT_NONCE = CONFIG.surveySubmitNonce || ''

// ── Helpers ──────────────────────────────────────────────────────────
function esc(s) { const d = document.createElement('div'); d.textContent = String(s ?? ''); return d.innerHTML }
function q(sel, ctx = document) { return ctx.querySelector(sel) }
function qa(sel, ctx = document) { return Array.from(ctx.querySelectorAll(sel)) }

// ── Mount all survey widgets on the page ─────────────────────────────
document.querySelectorAll('.blink-survey-widget').forEach(el => mountSurvey(el))

async function mountSurvey(el) {
  const surveyId  = el.dataset.surveyId
  const mode      = el.dataset.mode || 'embed'  // 'embed' | 'popup'
  const btnText   = el.dataset.buttonText || 'Take Survey'
  if (!surveyId) return

  // Fetch survey config
  const survey = await fetch(`/wp-json/blink/v1/survey/${surveyId}/`)
    .then(r => r.ok ? r.json() : null)
    .catch(() => null)
  if (!survey) {
    el.innerHTML = `<p style="color:#ef4444;font-size:13px">Survey not found.</p>`
    return
  }

  if (mode === 'popup') {
    mountPopup(el, survey, btnText)
  } else {
    mountEmbed(el, survey)
  }
}

// ── Build the survey player HTML ──────────────────────────────────────
function buildPlayer(survey) {
  const th       = survey.theme || {}
  const primary  = th.primary_color || ''
  const bg       = th.bg_color      || ''
  const textClr  = th.text_color    || ''
  const inlineStyle = [
    primary  ? `--sv-primary:${primary}`   : '',
    bg       ? `--sv-bg:${bg}`             : '',
    textClr  ? `--sv-text:${textClr}`      : '',
  ].filter(Boolean).join(';')

  return `
    <div class="blink-survey-wrap" ${inlineStyle ? `style="${inlineStyle}"` : ''} data-survey-id="${esc(survey.id)}">
      <div class="sv-progress"><div class="sv-progress-fill" style="width:0%"></div></div>
      <div class="sv-slides" tabindex="0">
        ${buildWelcomeSlide(survey)}
        ${(survey.questions || []).map((q, i) => buildQuestionSlide(q, i, survey.questions.length, survey.submit_text)).join('')}
        ${buildThankyouSlide(survey)}
      </div>
      <div class="sv-nav">
        <button class="sv-nav-btn sv-prev-btn" title="Previous" disabled>↑</button>
        <button class="sv-nav-btn sv-next-btn" title="Next">↓</button>
      </div>
    </div>`
}

function buildWelcomeSlide(survey) {
  return `
    <div class="sv-welcome">
      <div class="sv-welcome-title">${esc(survey.welcome_title || 'Welcome!')}</div>
      ${survey.welcome_subtitle ? `<div class="sv-welcome-sub">${esc(survey.welcome_subtitle)}</div>` : ''}
      <button class="sv-start-btn">
        ${esc(survey.button_text || 'Start Survey')}
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
      </button>
    </div>`
}

function buildThankyouSlide(survey) {
  return `
    <div class="sv-thankyou">
      <div class="sv-thankyou-icon">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
          <polyline points="22 4 12 14.01 9 11.01"/>
        </svg>
      </div>
      <div class="sv-thankyou-title">${esc(survey.thank_you_title || 'Thank you!')}</div>
      <div class="sv-thankyou-sub">${esc(survey.thank_you_message || 'Your response has been recorded.')}</div>
    </div>`
}

const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'

function buildQuestionSlide(question, index, total, submitText) {
  const isLast = index === total - 1
  let inputHtml = ''
  const q = question  // eslint-disable-line no-shadow

  if (q.type === 'short_text' || q.type === 'email') {
    inputHtml = `<div class="sv-input-wrap">
      <input class="sv-text-input" type="${q.type === 'email' ? 'email' : 'text'}"
        placeholder="${esc(q.placeholder || 'Type your answer here...')}"
        data-qid="${esc(q.id)}" autocomplete="off" />
      <div class="sv-error" style="display:none"></div>
    </div>`

  } else if (q.type === 'long_text') {
    inputHtml = `<div class="sv-input-wrap">
      <textarea class="sv-textarea" placeholder="${esc(q.placeholder || 'Type your answer here...')}"
        data-qid="${esc(q.id)}" rows="3"></textarea>
      <div class="sv-error" style="display:none"></div>
    </div>`

  } else if (q.type === 'single_choice' || q.type === 'multiple_choice') {
    const choices = (q.choices || []).map((c, ci) =>
      `<button class="sv-choice" data-qid="${esc(q.id)}" data-value="${esc(c)}" data-ci="${ci}" type="button">
        <span class="sv-choice-letter">${LETTERS[ci] || (ci + 1)}</span>
        <span>${esc(c)}</span>
      </button>`).join('')
    inputHtml = `<div class="sv-choices" data-qid="${esc(q.id)}" data-type="${q.type}">${choices}</div>
      <div class="sv-error" style="display:none"></div>`

  } else if (q.type === 'rating') {
    const max = q.max || 5
    const stars = Array.from({ length: max }, (_, i) =>
      `<span class="sv-star" data-val="${i + 1}" data-qid="${esc(q.id)}">★</span>`).join('')
    inputHtml = `<div class="sv-stars" data-qid="${esc(q.id)}">${stars}</div>
      <div class="sv-error" style="display:none"></div>`

  } else if (q.type === 'yes_no') {
    inputHtml = `<div class="sv-yn-wrap">
      <button class="sv-yn-btn" data-qid="${esc(q.id)}" data-value="yes" type="button">${esc(q.yes_label || 'Yes')}</button>
      <button class="sv-yn-btn" data-qid="${esc(q.id)}" data-value="no" type="button">${esc(q.no_label || 'No')}</button>
    </div>
    <div class="sv-error" style="display:none"></div>`
  }

  // Keyboard hint varies by question type
  const isChoice = q.type === 'single_choice' || q.type === 'multiple_choice'
  const isRating  = q.type === 'rating'
  const keyHint   = isChoice ? (q.choices || []).slice(0,5).map((_,i) => `<kbd>${LETTERS[i]}</kbd>`).join(' ') + ' to select'
                  : isRating  ? `<kbd>1</kbd>–<kbd>${q.max || 5}</kbd> to rate`
                  : `press <kbd>Enter ↵</kbd>`

  const okBtn = isLast
    ? `<button class="sv-submit-btn sv-ok-btn" type="button">
        ${esc(submitText || 'Submit')}
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
       </button>`
    : `<div class="sv-ok-wrap">
        <button class="sv-ok-btn" type="button">OK <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg></button>
        <span class="sv-ok-hint">${keyHint}</span>
      </div>`

  return `
    <div class="sv-slide" data-q-index="${index}" data-qid="${esc(q.id)}">
      <div class="sv-q-num">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
        ${index + 1} / ${total}
      </div>
      <div class="sv-q-title">${esc(q.title || '')}${q.required ? '<span class="sv-q-required">*</span>' : ''}</div>
      ${q.description ? `<div class="sv-q-desc">${esc(q.description)}</div>` : ''}
      ${inputHtml}
      ${okBtn}
    </div>`
}

// ── Embed mode ────────────────────────────────────────────────────────
function mountEmbed(el, survey) {
  el.innerHTML = buildPlayer(survey)
  // Add sv-embed AFTER innerHTML so the wrap exists in DOM
  const wrap = el.querySelector('.blink-survey-wrap')
  if (wrap) wrap.classList.add('sv-embed')
  initPlayer(wrap, survey)
}

// ── Popup mode ────────────────────────────────────────────────────────
function mountPopup(el, survey, btnText) {
  const overlayId = 'sv-overlay-' + survey.id
  el.innerHTML = `
    <button class="blink-survey-popup-btn" id="sv-open-${esc(survey.id)}">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
      ${esc(btnText)}
    </button>
    <div class="blink-survey-overlay" id="${esc(overlayId)}" role="dialog">
      <button class="sv-close-btn" id="sv-close-${esc(survey.id)}" aria-label="Close">×</button>
      ${buildPlayer(survey)}
    </div>`

  document.getElementById(`sv-open-${survey.id}`)?.addEventListener('click', () => {
    document.getElementById(overlayId)?.classList.add('open')
    document.getElementById(overlayId)?.querySelector('.sv-slides')?.focus()
  })
  document.getElementById(`sv-close-${survey.id}`)?.addEventListener('click', () => {
    document.getElementById(overlayId)?.classList.remove('open')
  })
  document.getElementById(overlayId)?.addEventListener('click', e => {
    if (e.target === document.getElementById(overlayId)) {
      document.getElementById(overlayId)?.classList.remove('open')
    }
  })

  initPlayer(document.getElementById(overlayId)?.querySelector('.blink-survey-wrap'), survey)
}

// ── Player init (shared for embed + popup) ────────────────────────────
function initPlayer(wrap, survey) {
  if (!wrap) return

  const slides      = q('.sv-slides', wrap)
  const progressBar = q('.sv-progress-fill', wrap)
  const prevBtn     = q('.sv-prev-btn', wrap)
  const nextBtn     = q('.sv-next-btn', wrap)
  const questions   = survey.questions || []
  const answers     = {}  // qid → value(s)

  // Slide indices: 0 = welcome, 1..N = questions, N+1 = thankyou
  const totalSlides = questions.length + 2
  let   currentIdx  = 0

  // Inject submit text into last question slide (preserve inner SVG icon)
  if (questions.length > 0) {
    const lastSlide = wrap.querySelector(`.sv-slide[data-q-index="${questions.length - 1}"]`)
    const submitBtn = lastSlide?.querySelector('.sv-submit-btn')
    if (submitBtn) {
      const svgIcon = submitBtn.querySelector('svg')
      submitBtn.innerHTML = esc(survey.submit_text || 'Submit')
      if (svgIcon) submitBtn.appendChild(svgIcon)
    }
  }

  // ── Navigation: show one slide at a time (JS-driven, no scroll-snap) ──
  function goTo(idx) {
    if (idx < 0 || idx >= totalSlides) return
    const slideEls = Array.from(slides.children)
    if (!slideEls[idx]) return

    const direction = idx > currentIdx ? 'forward' : 'back'
    currentIdx = idx

    // Hide all slides, show only the target
    slideEls.forEach((sl, i) => {
      sl.classList.remove('sv-active', 'sv-exit-forward', 'sv-exit-back')
      if (i === idx) {
        sl.classList.add('sv-active', direction === 'forward' ? 'sv-enter-forward' : 'sv-enter-back')
        // Remove enter class after animation
        setTimeout(() => sl.classList.remove('sv-enter-forward', 'sv-enter-back'), 320)
      }
    })

    // Update progress
    const pct = idx === 0 ? 0 : idx >= totalSlides - 1 ? 100 : Math.round((idx / (totalSlides - 1)) * 100)
    if (progressBar) progressBar.style.width = pct + '%'

    // Focus: text inputs get direct focus; other questions keep wrap focused for keyboard
    setTimeout(() => {
      if (idx > 0 && idx < totalSlides - 1) {
        const inp = slideEls[idx]?.querySelector('input, textarea')
        if (inp) inp.focus()
        else wrap.focus()  // keep keyboard listener active for choices/rating/yes-no
      } else {
        wrap.focus()
      }
    }, 320)

    if (prevBtn) prevBtn.disabled = idx <= 0
    if (nextBtn) nextBtn.disabled = idx >= totalSlides - 2
  }

  // ── Validation ───────────────────────────────────────────────────────
  function getAnswer(qidx) {
    const question = questions[qidx]
    if (!question) return null
    const qid = question.id
    return answers[qid] ?? null
  }
  function validateQuestion(qidx) {
    const question = questions[qidx]
    if (!question) return true
    if (!question.required) return true
    const ans = getAnswer(qidx)
    if (ans === null || ans === '' || (Array.isArray(ans) && ans.length === 0)) return false
    if (question.type === 'email' && ans) {
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(ans)
    }
    return true
  }
  function showError(qidx, msg) {
    const slideEls = slides.children
    const errEl = slideEls[qidx + 1]?.querySelector('.sv-error')
    if (errEl) { errEl.textContent = msg; errEl.style.display = ''; }
  }
  function clearError(qidx) {
    const slideEls = slides.children
    const errEl = slideEls[qidx + 1]?.querySelector('.sv-error')
    if (errEl) { errEl.textContent = ''; errEl.style.display = 'none'; }
  }

  // ── Advance to next question ──────────────────────────────────────────
  function advance() {
    if (currentIdx === 0) { goTo(1); return } // welcome → first question

    const qidx = currentIdx - 1  // 0-based question index
    if (qidx >= questions.length) return  // on thank-you already

    clearError(qidx)
    if (!validateQuestion(qidx)) {
      const q = questions[qidx]
      const msg = q.type === 'email' ? 'Please enter a valid email address.'
                : 'Please answer this question before continuing.'
      showError(qidx, msg)
      return
    }
    goTo(currentIdx + 1)
  }

  function goBack() {
    if (currentIdx > 0) goTo(currentIdx - 1)
  }

  // ── Welcome start button ──────────────────────────────────────────────
  q('.sv-start-btn', wrap)?.addEventListener('click', advance)

  // ── OK buttons ───────────────────────────────────────────────────────
  slides.addEventListener('click', e => {
    if (e.target.closest('.sv-ok-btn:not(.sv-submit-btn)')) { advance(); return }
    if (e.target.closest('.sv-submit-btn')) { submitSurvey(); return }
  })

  // ── Nav arrows ────────────────────────────────────────────────────────
  prevBtn?.addEventListener('click', goBack)
  nextBtn?.addEventListener('click', advance)

  // ── Keyboard: listen on wrap so focus doesn't need to be on slides ───
  wrap.setAttribute('tabindex', '0')
  wrap.addEventListener('keydown', e => {
    const slideEls  = Array.from(slides.children)
    const activeSlide = slideEls[currentIdx]
    if (!activeSlide) return

    const tag = document.activeElement?.tagName
    const inText = tag === 'INPUT' || tag === 'TEXTAREA'

    // Don't intercept text typing (except Enter + arrow keys)
    if (inText && !['Enter', 'ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight'].includes(e.key)) return

    switch (e.key) {
      case 'Enter':
        if (!e.shiftKey) { e.preventDefault(); advance() }
        break
      case 'ArrowDown':
      case 'ArrowRight':
        if (!inText) { e.preventDefault(); advance() }
        break
      case 'ArrowUp':
      case 'ArrowLeft':
        if (!inText) { e.preventDefault(); goBack() }
        break
      default: {
        // A-E: select that choice by letter
        const letter = e.key.toUpperCase()
        if (/^[A-E]$/.test(letter)) {
          const choices = activeSlide.querySelectorAll('.sv-choice')
          const target  = choices[letter.charCodeAt(0) - 65]
          if (target) { target.click(); e.preventDefault() }
          break
        }
        // 1-9: set rating by number
        const num = parseInt(e.key, 10)
        if (num >= 1 && num <= 9) {
          const star = activeSlide.querySelector(`.sv-star[data-val="${num}"]`)
          if (star) { star.click(); e.preventDefault() }
        }
        break
      }
    }
  })

  // ── Short text / email input ──────────────────────────────────────────
  slides.addEventListener('input', e => {
    const inp = e.target.closest('.sv-text-input, .sv-textarea')
    if (!inp) return
    const qid = inp.dataset.qid
    if (qid) answers[qid] = inp.value
  })

  // ── Single/multiple choice ─────────────────────────────────────────────
  slides.addEventListener('click', e => {
    const choice = e.target.closest('.sv-choice')
    if (!choice) return
    const qid  = choice.dataset.qid
    const val  = choice.dataset.value
    const type = wrap.querySelector(`.sv-choices[data-qid="${qid}"]`)?.dataset.type

    if (type === 'single_choice') {
      wrap.querySelectorAll(`.sv-choice[data-qid="${qid}"]`).forEach(c => c.classList.remove('selected'))
      choice.classList.add('selected')
      answers[qid] = val
      // Auto-advance after a short delay
      setTimeout(advance, 300)
    } else {
      choice.classList.toggle('selected')
      const selected = wrap.querySelectorAll(`.sv-choice[data-qid="${qid}"].selected`)
      answers[qid] = Array.from(selected).map(c => c.dataset.value)
    }
  })

  // ── Rating stars ──────────────────────────────────────────────────────
  slides.addEventListener('mouseover', e => {
    const star = e.target.closest('.sv-star')
    if (!star) return
    const qid = star.dataset.qid
    const val = +star.dataset.val
    wrap.querySelectorAll(`.sv-star[data-qid="${qid}"]`).forEach(s => {
      s.classList.toggle('lit', +s.dataset.val <= val)
    })
  })
  slides.addEventListener('mouseout', e => {
    const star = e.target.closest('.sv-star')
    if (!star) return
    const qid = star.dataset.qid
    const saved = answers[qid] ? +answers[qid] : 0
    wrap.querySelectorAll(`.sv-star[data-qid="${qid}"]`).forEach(s => {
      s.classList.toggle('lit', +s.dataset.val <= saved)
    })
  })
  slides.addEventListener('click', e => {
    const star = e.target.closest('.sv-star')
    if (!star) return
    const qid = star.dataset.qid
    const val = +star.dataset.val  // store as number
    answers[qid] = val
    wrap.querySelectorAll(`.sv-star[data-qid="${qid}"]`).forEach(s => {
      s.classList.toggle('lit', +s.dataset.val <= +val)
    })
    setTimeout(advance, 350)
  })

  // ── Yes/No ────────────────────────────────────────────────────────────
  slides.addEventListener('click', e => {
    const yn = e.target.closest('.sv-yn-btn')
    if (!yn) return
    const qid = yn.dataset.qid
    const val = yn.dataset.value
    wrap.querySelectorAll(`.sv-yn-btn[data-qid="${qid}"]`).forEach(b => b.classList.remove('selected'))
    yn.classList.add('selected')
    answers[qid] = val
    setTimeout(advance, 300)
  })

  // ── (Scroll sync removed — using JS-driven show/hide instead) ───────────
  if (false) { // dead code block — kept for git diff clarity
    let scrollTimer
    slides.addEventListener('scroll', () => {
    clearTimeout(scrollTimer)
    scrollTimer = setTimeout(() => {
      const slideEls = Array.from(slides.children)
      const scrollTop = slides.scrollTop
      const height    = slides.clientHeight
      const nearest   = Math.round(scrollTop / height)
      if (nearest !== currentIdx && nearest >= 0 && nearest < totalSlides) {
        currentIdx = nearest
        const pct = nearest === 0 ? 0 : nearest >= totalSlides - 1 ? 100
          : Math.round((nearest / (totalSlides - 1)) * 100)
        if (progressBar) progressBar.style.width = pct + '%'
        if (prevBtn) prevBtn.disabled = nearest <= 0
        if (nextBtn) nextBtn.disabled = nearest >= totalSlides - 2
      }
    }, 80)
  }) } // end dead code block

  // ── Submit ────────────────────────────────────────────────────────────
  async function submitSurvey() {
    // Validate last question
    const qidx = currentIdx - 1
    clearError(qidx)
    if (!validateQuestion(qidx)) {
      showError(qidx, 'Please answer this question before submitting.')
      return
    }

    const submitBtn = wrap.querySelector('.sv-submit-btn')
    if (submitBtn) { submitBtn.disabled = true; submitBtn.firstChild && submitBtn.firstChild.nodeType === 3 ? (submitBtn.firstChild.textContent = 'Submitting… ') : (submitBtn.innerHTML = 'Submitting…') }

    const body = new URLSearchParams({
      action:    'blink_survey_submit',
      nonce:     SUBMIT_NONCE,
      survey_id: survey.id,
      answers:   JSON.stringify(answers),
    })

    let submitted = false
    try {
      const res  = await fetch(AJAX_URL, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body }).catch(() => null)
      const data = res?.ok ? await res.json().catch(() => null) : null
      submitted = data?.success === true
    } catch (err) { console.error('[Blink Survey] submit error:', err) }

    if (submitted) {
      goTo(totalSlides - 1)  // Show thank-you
    } else {
      if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = survey.submit_text || 'Submit' }
      showError(qidx, 'Submission failed. Please try again.')
    }
  }

  // Initial render
  goTo(0)
}
