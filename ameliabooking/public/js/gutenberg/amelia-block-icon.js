/* eslint-disable quotes */
(function (wp) {
  var el = wp.element.createElement
  var useNeutralShortcodes = Boolean(window.wpAmeliaUseNeutralShortcodes)
  var shortcodeAliases = window.wpAmeliaShortcodeAliases || {}

  window.ameliaShortcodeTag = function (view, legacyTag) {
    return useNeutralShortcodes && shortcodeAliases[view] ? shortcodeAliases[view] : legacyTag
  }

  window.ameliaResolvePluginName = function () {
    var customName = window.wpAmeliaPluginName && String(window.wpAmeliaPluginName).trim()

    if (customName) {
      return customName
    }

    if (useNeutralShortcodes && window.wpAmeliaBuilderBrandName) {
      return String(window.wpAmeliaBuilderBrandName).trim() || 'Amelia'
    }

    return 'Amelia'
  }

  window.ameliaGutenbergLabel = function (label) {
    // Keep custom name, or default "Amelia" when white-label has no plugin name.
    label = String(label || '').replace(/\{pluginName\}/g, window.ameliaResolvePluginName())

    if (!useNeutralShortcodes) {
      return label
    }

    return label.replace(/\s\(Legacy\)$/, '')
  }

  function sanitizeLabels(labels) {
    Object.keys(labels || {}).forEach(function (key) {
      if (typeof labels[key] === 'string') {
        labels[key] = window.ameliaGutenbergLabel(labels[key])
        return
      }

      if (labels[key] && typeof labels[key] === 'object') {
        sanitizeLabels(labels[key])
      }
    })
  }

  // Always resolve {pluginName}; also strip brand when neutral shortcodes are active.
  sanitizeLabels(window.wpAmeliaLabels)

  window.ameliaGutenbergHelpLink = function (href, style) {
    if (useNeutralShortcodes) {
      return null
    }

    return el(
      "a",
      {href: href, target: "_blank", rel: "noopener noreferrer", style: style},
      "Start working with Amelia WordPress Appointment Booking plugin"
    )
  }

  // Shared Amelia block icon.
  // White-label + custom image: uploaded brand logo.
  // White-label without image / no white-label: Amelia logo.
  function createAmeliaSvgIcon() {
    return el(
      "svg",
      {
        width: "20",
        height: "20",
        viewBox: "0 0 20 20",
        fill: "none",
        xmlns: "http://www.w3.org/2000/svg"
      },
      el("path", {
        d: "M11.0084 1.32972V7.10632C11.0084 7.58281 11.2628 8.02212 11.675 8.25862L16.6701 11.1222C17.5529 11.6284 18.6513 10.9892 18.6513 9.96993V4.22064C18.6513 3.74647 18.3991 3.30833 17.9893 3.07124L12.9942 0.179748C12.1114 -0.331029 11.0078 0.307587 11.0078 1.32914L11.0084 1.32972Z",
        fill: "#4A3BD6"
      }),
      el("path", {
        d: "M9.64395 1.32972V7.10632C9.64395 7.58281 9.3895 8.02212 8.97739 8.25862L3.98222 11.1222C3.09946 11.6284 2.00108 10.9892 2.00108 9.96993V4.22064C2.00108 3.74647 2.25321 3.30833 2.663 3.07124L7.65817 0.179748C8.54093 -0.331029 9.64453 0.307587 9.64453 1.32914L9.64395 1.32972Z",
        fill: "#7165DF"
      }),
      el("path", {
        d: "M9.5927 9.40127L4.56913 12.2811C3.68231 12.7896 3.67941 14.0709 4.56449 14.5828L9.58806 17.4906C9.99785 17.7277 10.5027 17.7277 10.9119 17.4906L15.9355 14.5828C16.8206 14.0709 16.8177 12.7896 15.9308 12.2811L10.9073 9.40127C10.4998 9.16767 10.0002 9.16767 9.5927 9.40127Z",
        fill: "#9E94F8"
      })
    )
  }

  function createBlockIcon() {
    var imageUrl = useNeutralShortcodes && window.wpAmeliaPluginImage
      ? String(window.wpAmeliaPluginImage).trim()
      : ''

    if (imageUrl) {
      return el("img", {
        src: imageUrl,
        alt: "",
        width: 20,
        height: 20,
        style: {
          objectFit: "contain",
          display: "block"
        }
      })
    }

    return createAmeliaSvgIcon()
  }

  window.ameliaBlockIcon = createBlockIcon()

  // Shared Gutenberg helpers (icon script loads first for all Amelia blocks).
  window.ameliaGutenbergShared = window.ameliaGutenbergShared || {}

  /**
   * Applies attributes the block derives on its own (not user edits), e.g. the short_code built from the block
   * options or a generated trigger id. Only changed values are set, and the change is marked as not persistent,
   * so just opening a post whose stored values differ does not mark the post as changed (and adds no undo level).
   * The values are saved with the next real change, as before.
   */
  window.ameliaGutenbergShared.syncAttributes = function (props, nextAttributes) {
    var changed = {}
    var hasChanges = false

    Object.keys(nextAttributes).forEach(function (key) {
      if (props.attributes[key] !== nextAttributes[key]) {
        changed[key] = nextAttributes[key]
        hasChanges = true
      }
    })

    if (!hasChanges) {
      return
    }

    var data = window.wp && window.wp.data ? window.wp.data : null
    var inEditor = data && props.clientId && !!data.select('core/block-editor').getBlock(props.clientId)

    if (!inEditor) {
      // Block rendered outside the main editor store (e.g. a preview registry).
      props.setAttributes(changed)

      return
    }

    var blockEditor = data.dispatch('core/block-editor')

    if (typeof blockEditor.__unstableMarkNextChangeAsNotPersistent === 'function') {
      blockEditor.__unstableMarkNextChangeAsNotPersistent()
    }

    // Only this block: props.setAttributes applies to every selected block of the same type when several are
    // selected (e.g. a multi-block duplicate), which would copy one block's derived values onto the others.
    blockEditor.updateBlockAttributes(props.clientId, changed)
  }

  /**
   * Keeps the derived short_code attribute in sync with the block options (see syncAttributes).
   */
  window.ameliaGutenbergShared.syncShortCode = function (props, shortCode) {
    window.ameliaGutenbergShared.syncAttributes(props, {short_code: shortCode})
  }

  // Generated button trigger id => client id of the block that owns it in this editor session. Shared by the Step
  // Booking Button and Events List Booking Button blocks: both put the id on the page as an HTML id.
  var autoTriggerOwners = {}

  /**
   * Claims a generated trigger id for a block. The first block that mounts with an id owns it for the session: on
   * load that is the earlier block in the document; later, a pasted or duplicated copy mounts after the original
   * wherever it is placed, so the copy is the one that gets a new id and the original keeps its own. An owner that
   * is no longer in the editor (deleted, cut, re-parsed) gives up the id.
   *
   * @param {string} clientId This block's client id.
   * @param {string} trigger  This block's auto_trigger.
   *
   * @return {boolean} false when another block in the editor owns the id, so this block needs a new one.
   */
  window.ameliaGutenbergShared.claimAutoTrigger = function (clientId, trigger) {
    var data = window.wp && window.wp.data ? window.wp.data : null
    var blockEditor = data ? data.select('core/block-editor') : null

    if (!trigger || !blockEditor || !blockEditor.getBlock(clientId)) {
      // Not in the main editor store (e.g. a preview): nothing to compare with.
      return true
    }

    var owner = autoTriggerOwners[trigger]

    if (owner && owner !== clientId) {
      var ownerAttributes = blockEditor.getBlock(owner) ? blockEditor.getBlockAttributes(owner) : null

      if (ownerAttributes && !ownerAttributes.trigger && ownerAttributes.auto_trigger === trigger) {
        return false
      }
    }

    autoTriggerOwners[trigger] = clientId

    return true
  }

  // Enables the hover preview card in the block inserter.
  // Gutenberg shows "No preview available." when `example` is missing.
  window.ameliaGutenbergShared.getBlockExample = function () {
    return {
      // The card renders the example at this width and scales it down, so it shows the desktop image.
      viewportWidth: 600,
      attributes: {
        ameliaInserterPreview: true
      }
    }
  }

  window.ameliaGutenbergShared.isInserterPreview = function (attributes) {
    return !!(attributes && attributes.ameliaInserterPreview)
  }

  window.ameliaGutenbergShared.getBlockPreview = function (preview) {
    preview = preview || {}

    return el('div', {className: 'amelia-gutenberg-preview'},
      el('img', {
        src: preview.src || '',
        alt: '',
        style: {maxWidth: '100%', height: 'auto', display: 'block', margin: '0 auto'}
      })
    )
  }

  window.ameliaGutenbergShared.getSharedShortcodeDepricatedAttributes = function () {
    return {
      ivy: {type: 'string', default: ''},
      trigger: {type: 'string', default: ''},
      trigger_type: {type: 'string', default: 'id'},
      in_dialog: {type: 'boolean', default: false},
    }
  }

  window.ameliaGutenbergShared.getSharedShortcodeAttributes = function () {
    return {
      ivy: {
        type: 'string',
        default: ''
      },
      trigger: {
        type: 'string',
        default: ''
      },
      trigger_type: {
        type: 'string',
        default: 'id'
      },
      in_dialog: {
        type: 'boolean',
        default: false
      },
    }
  }

  window.ameliaGutenbergShared.setSharedShortcodeElements = function (inspectorElements, components, attributes, props, options, data) {
    inspectorElements.push(el(components.TextControl, {
      id: 'amelia-js-trigger',
      label: wpAmeliaLabels.manually_loading,
      value: attributes.trigger,
      help: wpAmeliaLabels.manually_loading_description,
      onChange: function (TextControl) {
        return props.setAttributes({trigger: TextControl})
      }
    }))

    if (attributes.trigger) {
      inspectorElements.push(el(components.SelectControl, {
        id: 'amelia-js-trigger_type',
        label: wpAmeliaLabels.trigger_type,
        value: attributes.trigger_type,
        options: options.trigger_type,
        help: wpAmeliaLabels.trigger_type_tooltip,
        onChange: function (selectControl) {
          return props.setAttributes({trigger_type: selectControl})
        }
      }))

      inspectorElements.push(el(components.PanelRow,
        {},
        el('label', {htmlFor: 'amelia-js-in-dialog'}, wpAmeliaLabels.in_dialog),
        el(components.FormToggle, {
          id: 'amelia-js-in-dialog',
          checked: attributes.in_dialog,
          onChange: function () {
            return props.setAttributes({in_dialog: !props.attributes.in_dialog})
          }
        })
      ))
    }
    
    if (!attributes.trigger && data.ivy && data.ivy.length) {
      inspectorElements.push(el(components.SelectControl, {
        id: "amelia-js-select-ivy",
        label: wpAmeliaLabels.ivy,
        help: wpAmeliaLabels.ivy_tooltip,
        value: String(attributes.ivy),
        options: data.ivy,
        onChange: function (selectControl) {
          return props.setAttributes({ivy: selectControl})
        }
      }))
    }
  }

  window.ameliaGutenbergShared.getSharedShortcodeString = function (attributes) {
    let shortCode = ''

    if (attributes.trigger) {
      shortCode += ' trigger=' + attributes.trigger + ''
    }

    if (attributes.trigger && attributes.trigger_type) {
      shortCode += ' trigger_type=' + attributes.trigger_type + ''
    }

    if (attributes.trigger && attributes.in_dialog) {
      shortCode += ' in_dialog=1'
    }

    if (attributes.trigger === '' && attributes.ivy) {
      shortCode += ' ivy=' + attributes.ivy + ''
    }

    return shortCode
  }
})(window.wp)
