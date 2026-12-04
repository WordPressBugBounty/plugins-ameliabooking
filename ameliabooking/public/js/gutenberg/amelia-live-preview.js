/**
 * Live editor preview for Amelia blocks.
 *
 * Renders the real frontend form (admin-ajax preview document) in a double-buffered iframe:
 * the next preview loads hidden behind the current one and is promoted in place once its form has mounted.
 * The request is POSTed into the iframe, and the first load waits until the block is near the canvas viewport.
 *
 * Usage in a block edit(): window.ameliaGutenbergLivePreview.render(attributes.short_code, fallback)
 */
(function (wp) {
  var el = wp.element.createElement
  var useState = wp.element.useState
  var useEffect = wp.element.useEffect
  var useRef = wp.element.useRef

  var config = window.wpAmeliaGutenbergLivePreview || {}
  var strings = config.strings || {}

  var MESSAGE_HEIGHT = 'ameliaGutenbergLivePreviewHeight'
  var MESSAGE_ERROR = 'ameliaGutenbergLivePreviewError'
  var DEBOUNCE_MS = 500
  var LOAD_TIMEOUT_MS = 20000
  // Placeholder height before the first preview has reported its size.
  var DEFAULT_HEIGHT = 480
  // Start loading a little before the block scrolls into view.
  var LAZY_ROOT_MARGIN = '200px 0px'

  var instanceCounter = 0

  var nonce = config.nonce || ''
  var nonceRequest = null

  // The nonce printed on page load expires in long editor sessions; fetch a fresh one (shared by all blocks).
  function refreshNonce () {
    if (nonceRequest) {
      return nonceRequest
    }

    var body = new URLSearchParams()
    body.set('action', config.nonceRefreshAction)

    nonceRequest = window.fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (response) {
        return response.json()
      })
      .then(function (json) {
        nonceRequest = null

        if (!json || !json.success || !json.data || !json.data.nonce) {
          throw new Error('Amelia live preview: nonce refresh failed')
        }

        nonce = json.data.nonce

        return nonce
      }, function (error) {
        nonceRequest = null

        throw error
      })

    return nonceRequest
  }

  /**
   * POST the preview request into the iframe through a hidden form targeting it by name, so the short code is not
   * part of a URL. Each iframe is submitted exactly once and later replaced, never reloaded, so the browser never
   * asks to resubmit the form.
   */
  function submitPreview (iframe, shortCode) {
    var doc = iframe.ownerDocument
    var form = doc.createElement('form')
    var fields = {
      action: config.action,
      nonce: nonce,
      short_code: shortCode
    }

    // Attributes, not properties: the "action" input would shadow form.action.
    form.setAttribute('method', 'post')
    form.setAttribute('action', config.ajaxUrl)
    form.setAttribute('target', iframe.name)
    form.style.display = 'none'

    Object.keys(fields).forEach(function (name) {
      var input = doc.createElement('input')
      input.type = 'hidden'
      input.name = name
      input.value = fields[name]
      form.appendChild(input)
    })

    doc.body.appendChild(form)
    form.submit()
    doc.body.removeChild(form)
  }

  /**
   * Observe whether the block is near the viewport of the document it is rendered in (the iframed editor canvas
   * or the editor page). Calls back with true right away when IntersectionObserver is not available.
   */
  function observeVisibility (node, callback) {
    var view = node.ownerDocument && node.ownerDocument.defaultView
    var Observer = (view && view.IntersectionObserver) || window.IntersectionObserver

    if (!Observer) {
      callback(true)

      return function () {}
    }

    var onChange = function (entries) {
      callback(entries[entries.length - 1].isIntersecting)
    }

    var observer

    try {
      // The canvas document as root, so the margin applies inside the canvas iframe and not to the top window.
      observer = new Observer(onChange, { root: node.ownerDocument, rootMargin: LAZY_ROOT_MARGIN })
    } catch (e) {
      observer = new Observer(onChange, { rootMargin: LAZY_ROOT_MARGIN })
    }

    observer.observe(node)

    return function () {
      observer.disconnect()
    }
  }

  function renderLoader (modifier, text) {
    return el(
      'div',
      {
        className: 'amelia-live-preview__loader amelia-live-preview__loader--' + modifier,
        role: 'status'
      },
      el('span', { className: 'amelia-live-preview__spinner', 'aria-hidden': 'true' }),
      el('span', { className: 'amelia-live-preview__loader-text' }, text)
    )
  }

  function renderError (modifier, onRetry) {
    return el(
      'div',
      {
        className: 'amelia-live-preview__error amelia-live-preview__error--' + modifier,
        role: 'alert'
      },
      el('span', {}, strings.error),
      el(
        'button',
        {
          type: 'button',
          className: 'amelia-live-preview__retry',
          onClick: function (event) {
            event.stopPropagation()
            onRetry()
          }
        },
        strings.retry
      )
    )
  }

  /**
   * At most two iframes per block, rendered as one keyed list in creation order (moving an iframe in the DOM
   * would reload it):
   * - active: the visible preview,
   * - pending: the next preview loading hidden behind it, promoted in place once its form has mounted.
   */
  function AmeliaLivePreview (props) {
    var shortCode = props.shortCode

    var debouncedState = useState(shortCode)
    var debouncedShortCode = debouncedState[0]
    var setDebouncedShortCode = debouncedState[1]

    // Frames are {token, shortCode, height, retried}; error is set when the last load failed.
    var previewState = useState({ active: null, pending: null, error: false })
    var preview = previewState[0]
    var setPreviewState = previewState[1]

    var reloadState = useState(0)
    var reloadKey = reloadState[0]
    var setReloadKey = reloadState[1]

    var inViewState = useState(false)
    var inView = inViewState[0]
    var setInView = inViewState[1]

    var instanceId = useState(function () {
      return ++instanceCounter
    })[0]

    var containerRef = useRef(null)
    var iframesRef = useRef({})
    var loadTimeoutRef = useRef(null)
    var tokenRef = useRef(0)
    var handledReloadRef = useRef(0)
    var mountedRef = useRef(true)
    // Mirror of the preview state for the message listener and async callbacks.
    var previewRef = useRef(preview)

    function update (changes) {
      previewRef.current = Object.assign({}, previewRef.current, changes)
      setPreviewState(previewRef.current)
    }

    function clearLoadTimeout () {
      if (loadTimeoutRef.current) {
        window.clearTimeout(loadTimeoutRef.current)
        loadTimeoutRef.current = null
      }
    }

    function isPending (token) {
      return !!previewRef.current.pending && previewRef.current.pending.token === token
    }

    function fail (token) {
      if (!mountedRef.current || !isPending(token)) {
        return
      }

      clearLoadTimeout()
      update({ pending: null, error: true })
    }

    function startPending (nextShortCode, retried) {
      clearLoadTimeout()

      tokenRef.current += 1

      var token = tokenRef.current

      update({ pending: { token: token, shortCode: nextShortCode, height: 0, retried: retried }, error: false })

      loadTimeoutRef.current = window.setTimeout(function () {
        fail(token)
      }, LOAD_TIMEOUT_MS)
    }

    function tokenForSource (source) {
      var iframes = iframesRef.current

      for (var token in iframes) {
        if (Object.prototype.hasOwnProperty.call(iframes, token) && iframes[token].contentWindow === source) {
          return parseInt(token, 10)
        }
      }

      return 0
    }

    useEffect(function () {
      var timer = window.setTimeout(function () {
        setDebouncedShortCode(shortCode)
      }, DEBOUNCE_MS)

      return function () {
        window.clearTimeout(timer)
      }
    }, [shortCode])

    useEffect(function () {
      function onMessage (event) {
        var data = event.data

        if (
          event.origin !== window.location.origin ||
          !data ||
          (data.type !== MESSAGE_HEIGHT && data.type !== MESSAGE_ERROR)
        ) {
          return
        }

        var token = tokenForSource(event.source)
        var active = previewRef.current.active
        var pending = previewRef.current.pending
        var height = parseInt(data.height, 10) || 0

        if (isPending(token)) {
          if (data.type === MESSAGE_ERROR) {
            if (data.reason === 'nonce' && !pending.retried) {
              refreshNonce().then(function () {
                if (mountedRef.current && isPending(token)) {
                  startPending(pending.shortCode, true)
                }
              }, function () {
                fail(token)
              })

              return
            }

            fail(token)

            return
          }

          // Promote only once the form itself has mounted (the document reports ready); a page that merely has
          // some height (notice, banner, theme header) keeps waiting and ends in the load timeout with Retry.
          if (data.ready === true && height) {
            clearLoadTimeout()
            update({ active: Object.assign({}, pending, { height: height }), pending: null, error: false })
          }

          return
        }

        // The shown preview keeps reporting its size (not while the next one loads behind it).
        if (
          active &&
          active.token === token &&
          !pending &&
          data.type === MESSAGE_HEIGHT &&
          height &&
          height !== active.height
        ) {
          update({ active: Object.assign({}, active, { height: height }) })
        }
      }

      window.addEventListener('message', onMessage)

      return function () {
        window.removeEventListener('message', onMessage)
      }
    }, [])

    useEffect(function () {
      if (!containerRef.current) {
        setInView(true)

        return
      }

      // Stays connected: a loaded preview is kept, but changes made while it is off-screen wait until it is back.
      return observeVisibility(containerRef.current, setInView)
    }, [])

    useEffect(function () {
      // Off-screen: defer the first load and any change (including a Retry) until the block is visible.
      if (!inView) {
        return
      }

      var forced = reloadKey !== handledReloadRef.current
      handledReloadRef.current = reloadKey

      var active = previewRef.current.active
      var pending = previewRef.current.pending

      if (!forced && active && active.shortCode === debouncedShortCode) {
        // Back to what is already shown: drop a pending load for another value.
        if (pending) {
          clearLoadTimeout()
          update({ pending: null })
        }

        return
      }

      if (!forced && pending && pending.shortCode === debouncedShortCode) {
        return
      }

      startPending(debouncedShortCode, false)
    }, [debouncedShortCode, reloadKey, inView])

    var pendingToken = preview.pending ? preview.pending.token : 0

    // Submit each new pending iframe once, after it is in the DOM.
    useEffect(function () {
      var iframe = iframesRef.current[pendingToken]

      if (iframe) {
        submitPreview(iframe, previewRef.current.pending.shortCode)
      }
    }, [pendingToken])

    useEffect(function () {
      mountedRef.current = true

      return function () {
        mountedRef.current = false
        clearLoadTimeout()
      }
    }, [])

    function retry () {
      setReloadKey(reloadKey + 1)
    }

    var active = preview.active
    var stackHeight = (active && active.height) || DEFAULT_HEIGHT

    return el(
      'div',
      { className: 'amelia-live-preview', ref: containerRef },
      // Also shown while the block waits to scroll into view.
      !active && !preview.error ? renderLoader('full', strings.loading) : null,
      !active && preview.error ? renderError('full', retry) : null,
      el(
        'div',
        {
          className: 'amelia-live-preview__frame-stack',
          style: { minHeight: stackHeight + 'px' }
        },
        [active, preview.pending].filter(Boolean).map(function (frame) {
          var isActive = frame === active
          var token = frame.token

          return el('iframe', {
            key: 'frame-' + token,
            ref: function (node) {
              if (node) {
                iframesRef.current[token] = node
              } else {
                delete iframesRef.current[token]
              }
            },
            name: 'amelia-live-preview-' + instanceId + '-' + token,
            className: 'amelia-live-preview__iframe amelia-live-preview__iframe--' + (isActive ? 'active' : 'pending'),
            title: strings.iframeTitle,
            tabIndex: -1,
            'aria-hidden': isActive ? undefined : 'true',
            style: isActive ? { height: stackHeight + 'px' } : undefined
          })
        }),
        active && preview.pending ? renderLoader('updating', strings.updating) : null
      ),
      // A failed update keeps the previous preview and shows the error below it.
      active && preview.error ? renderError('note', retry) : null,
      el('div', {
        className: 'amelia-live-preview__overlay',
        'aria-hidden': 'true'
      })
    )
  }

  /**
   * Shown instead of the preview by events blocks when there are no upcoming events, so the editor does not render
   * an empty form.
   */
  function renderNoEvents () {
    return el(
      'div',
      { className: 'amelia-live-preview-empty' },
      el('p', { className: 'amelia-live-preview-empty__text' }, strings.noUpcomingEvents),
      config.eventsUrl
        ? el(
          'a',
          {
            className: 'amelia-live-preview-empty__button components-button is-primary',
            href: config.eventsUrl,
            // The block is rendered inside the editor canvas iframe; open the admin page in the main window.
            target: '_top'
          },
          strings.createEvent
        )
        : null
    )
  }

  window.ameliaGutenbergLivePreview = {
    renderNoEvents: renderNoEvents,
    /**
     * @param {string} shortCode    The shortcode to preview.
     * @param {Function} [fallback] Returns the static preview when the short code is a notice, not a shortcode.
     */
    render: function (shortCode, fallback) {
      if (typeof shortCode === 'string' && shortCode.indexOf('[') === 0) {
        return el(AmeliaLivePreview, { shortCode: shortCode })
      }

      return fallback ? fallback() : null
    }
  }
})(window.wp)
