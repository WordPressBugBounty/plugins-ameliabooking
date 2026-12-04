import { settings } from '../../../plugins/settings'

const AUTHORIZATION_ENDPOINT = 'https://www.facebook.com/v19.0/dialog/oauth'
const POPUP_FEATURES = 'width=580,height=400'
const POLL_INTERVAL = 250

function createState() {
  const bytes = new Uint8Array(16)
  window.crypto.getRandomValues(bytes)

  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

function readRedirectParams(location) {
  const params = new URLSearchParams(location.search)

  new URLSearchParams(location.hash.replace(/^#/, '')).forEach((value, key) => {
    params.set(key, value)
  })

  return params
}

/**
 * Open the Facebook OAuth dialog in a popup and resolve with the authorization code.
 * The caller POSTs { code, redirectUri } to /users/authentication/facebook, where the
 * code is exchanged for an access token with the same redirect URI.
 *
 * @returns {Promise<{code: string, redirectUri: string}>}
 */
function useFacebookAuthorizationCode() {
  const redirectUri = window.location.origin
  const redirectUrl = new URL(redirectUri)
  const state = createState()

  const query = new URLSearchParams({
    response_type: 'code',
    client_id: settings.socialLogin.facebookAppId,
    redirect_uri: redirectUri,
    display: 'popup',
    scope: 'email',
    state,
  })

  return new Promise((resolve, reject) => {
    const popup = window.open(`${AUTHORIZATION_ENDPOINT}?${query}`, 'facebook', POPUP_FEATURES)

    if (!popup) {
      reject(new Error('Facebook login popup was blocked'))
      return
    }

    popup.focus?.()

    const interval = setInterval(() => {
      if (popup.closed) {
        clearInterval(interval)
        reject(new Error('Facebook login popup was closed'))
        return
      }

      let location
      try {
        // Throws while the popup is still on facebook.com (cross-origin)
        location = new URL(popup.location.href)
      } catch {
        return
      }

      if (location.origin !== redirectUrl.origin || location.pathname !== redirectUrl.pathname) {
        return
      }

      clearInterval(interval)
      popup.close()

      const params = readRedirectParams(location)

      if (params.get('error')) {
        reject(new Error(params.get('error_description') || params.get('error')))
      } else if (params.get('state') !== state) {
        reject(new Error('Facebook login state mismatch'))
      } else if (!params.get('code')) {
        reject(new Error('Facebook login returned no authorization code'))
      } else {
        resolve({ code: params.get('code'), redirectUri })
      }
    }, POLL_INTERVAL)
  })
}

export { useFacebookAuthorizationCode }
