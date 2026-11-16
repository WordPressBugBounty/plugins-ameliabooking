window.ameliaShortcodeTag = function (view, legacyTag) {
  return window.wpAmeliaUseNeutralShortcodes && window.wpAmeliaShortcodeAliases && window.wpAmeliaShortcodeAliases[view]
    ? window.wpAmeliaShortcodeAliases[view]
    : legacyTag
}

window.ameliaResolveShortcodeTag = function (view, legacyTag) {
  return typeof window.ameliaShortcodeTag === 'function'
    ? window.ameliaShortcodeTag(view, legacyTag)
    : legacyTag
}

window.ameliaResolvePluginName = function () {
  var customName = window.wpAmeliaPluginName && String(window.wpAmeliaPluginName).trim()

  if (customName) {
    return customName
  }

  if (window.wpAmeliaUseNeutralShortcodes && window.wpAmeliaBuilderBrandName) {
    return String(window.wpAmeliaBuilderBrandName).trim() || 'Amelia'
  }

  return 'Amelia'
}

window.ameliaDiviLabel = function (label) {
  // Keep custom name, or default "Amelia" when white-label has no plugin name.
  return String(label || '').replace(/\{pluginName\}/g, window.ameliaResolvePluginName())
}

var sanitizeLabels = function (labels) {
  Object.keys(labels || {}).forEach(function (key) {
    if (typeof labels[key] === 'string') {
      labels[key] = window.ameliaDiviLabel(labels[key])
      return
    }

    if (labels[key] && typeof labels[key] === 'object') {
      sanitizeLabels(labels[key])
    }
  })
}

sanitizeLabels(window.wpAmeliaLabels)
