import httpClient from '../../../plugins/axios'
import { reactive } from 'vue'
import { useCart } from './cart'
import { usePaymentAmountData } from './booking'

const globalLabels = reactive(window.wpAmeliaLabels)

// Latest coupon validation per form store. Removal, editing the code, and a newer
// validation supersede it, so an earlier response cannot write that code back.
const couponValidations = new WeakMap()

function beginCouponValidation(store) {
  let validationId = (couponValidations.get(store) || 0) + 1

  couponValidations.set(store, validationId)

  return validationId
}

function isCurrentCouponValidation(store, validationId) {
  return couponValidations.get(store) === validationId
}

function invalidateCouponValidation(store) {
  beginCouponValidation(store)
}

async function refreshPaymentAmount(store, module) {
  return usePaymentAmountData(store, (refreshError) => {
    store.commit(`${module}/setError`, refreshError)
  })
}

async function validateCoupon(store, callback) {
  let validationId = beginCouponValidation(store)
  let type = store.getters['bookableType/getType']
    ? 'event'
    : store.getters['booking/getBookableType']
  let module = type === 'event' ? 'coupon' : 'booking'
  let customerModule = type === 'event' ? 'customerInfo' : 'booking'
  let coupon = store.getters[`${module}/getCoupon`]
  if (coupon.code) {
    try {
      const response = await httpClient.post('/coupons/validate', {
        code: coupon.code,
        id: getCouponEntityIds(store),
        type: type,
        user: {
          firstName: store.getters[`${customerModule}/getCustomerFirstName`],
          lastName: store.getters[`${customerModule}/getCustomerLastName`],
          email: store.getters[`${customerModule}/getCustomerEmail`],
        },
        count: coupon.bookingsCount ? coupon.bookingsCount : 1,
      })

      if (!isCurrentCouponValidation(store, validationId)) {
        return
      }

      store.commit(`${module}/setCoupon`, {
        code: response.data.data.coupon.code,
        deduction: response.data.data.coupon.deduction,
        discount: response.data.data.coupon.discount,
        limit: response.data.data.limit,
        required: coupon.required,
        bookingsCount: coupon.bookingsCount,
        servicesIds: response.data.data.coupon.serviceList.map((i) => i.id),
      })

      // A failed refresh leaves the coupon committed but the amounts stale, so surface
      // the error and stop rather than letting consumers act on the old totals.
      if (!(await refreshPaymentAmount(store, module))) {
        return
      }

      if (!isCurrentCouponValidation(store, validationId)) {
        return
      }

      callback()
    } catch (e) {
      if (!isCurrentCouponValidation(store, validationId)) {
        return
      }

      store.commit(`${module}/setCoupon`, {
        code: coupon.code,
        deduction: 0,
        discount: 0,
        limit: 0,
        required: coupon.required,
        bookingsCount: coupon.bookingsCount,
        servicesIds: [],
      })

      let message = e.response.data.message

      if ('couponUnknown' in e.response.data.data && e.response.data.data.couponUnknown === true) {
        message = globalLabels.coupon_unknown
      } else if (
        'couponInvalid' in e.response.data.data &&
        e.response.data.data.couponInvalid === true
      ) {
        message = globalLabels.coupon_invalid
      } else if (
        'couponMissing' in e.response.data.data &&
        e.response.data.data.couponMissing === true
      ) {
        message = globalLabels.coupon_missing
      } else if ('emailError' in e.response.data.data && e.response.data.data.emailError === true) {
        message = globalLabels.email_exist_error
      } else if ('phoneError' in e.response.data.data && e.response.data.data.phoneError === true) {
        message = globalLabels.phone_exist_error
      }

      if (!(await refreshPaymentAmount(store, module))) {
        return
      }

      if (!isCurrentCouponValidation(store, validationId)) {
        return
      }

      store.commit(`${module}/setError`, message)

      callback()
    }
  } else {
    store.commit(`${module}/setCoupon`, {
      code: '',
      deduction: 0,
      discount: 0,
      limit: 0,
      required: coupon.required,
      bookingsCount: coupon.bookingsCount,
    })
  }
}

function getCouponEntityIds(store) {
  let cart = useCart(store)
  let type =
    cart.length > 1
      ? 'cart'
      : store.getters['bookableType/getType']
        ? 'event'
        : store.getters['booking/getBookableType']
  let ids = []
  switch (type) {
    case 'event':
      ids = store.getters['eventBooking/getSelectedEventId']
      break
    case 'cart':
      ids = useCart(store)
        .filter((i) => i.serviceId && i.serviceId in i.services)
        .map((i) => i.serviceId)
      ids = [...new Set(ids)].join(',')
      break
    case 'appointment':
    case 'package':
      ids = store.getters['entities/getBookableFromBookableEntities'](
        store.getters['booking/getSelection'],
      ).id
      break
  }
  return ids
}

async function clearCoupon(store, callback) {
  let validationId = beginCouponValidation(store)

  let type = store.getters['bookableType/getType']
    ? 'event'
    : store.getters['booking/getBookableType']
  let module = type === 'event' ? 'coupon' : 'booking'
  let coupon = store.getters[`${module}/getCoupon`]
  let previousCoupon = {
    code: coupon.code,
    deduction: coupon.deduction,
    discount: coupon.discount,
    limit: coupon.limit,
    required: coupon.required,
    bookingsCount: coupon.bookingsCount,
    servicesIds: Array.isArray(coupon.servicesIds) ? coupon.servicesIds.slice() : [],
  }

  store.commit(module === 'coupon' ? 'coupon/setCode' : 'booking/setCouponCode', '')

  // The summary still shows the discounted total when the refresh fails, so put the coupon
  // back. Leaving it cleared would book without the discount the customer still sees.
  if (!(await refreshPaymentAmount(store, module))) {
    if (isCurrentCouponValidation(store, validationId)) {
      store.commit(`${module}/setCoupon`, previousCoupon)
    }

    return
  }

  if (!isCurrentCouponValidation(store, validationId)) {
    return
  }

  callback()
}

export { validateCoupon, clearCoupon, invalidateCouponValidation }
