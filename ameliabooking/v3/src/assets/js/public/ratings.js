import { reactive } from 'vue'
import httpClient from '../../../plugins/axios.js'

// Summaries are shared by every form on the page, so they are requested once.
const ratingsState = reactive({
  employee: {},
  service: {},
})

let ratingsRequest = null

function useRatingTargets(settings) {
  let targets = { employee: false, service: false }

  let reviews = settings?.reviews

  if (!reviews) {
    return targets
  }

  switch (reviews.rateWhat) {
    case 'employees':
      targets.employee = true
      break
    case 'appointments':
      targets.service = true
      break
    case 'all':
      targets.employee = !!reviews.scope?.employees
      targets.service = !!reviews.scope?.appointments
      break
  }

  return targets
}

function setRatings(type, items) {
  ;(items || []).forEach((item) => {
    ratingsState[type][item.id] = {
      averageRating: item.averageRating,
      reviewCount: item.reviewCount,
    }
  })
}

function useRatingsLoad(settings) {
  let targets = useRatingTargets(settings)

  if (!targets.employee && !targets.service) {
    return Promise.resolve()
  }

  if (!ratingsRequest) {
    ratingsRequest = httpClient
      .get('/reviews/ratings')
      .then((response) => {
        setRatings('employee', response.data.data.employeeRatings)
        setRatings('service', response.data.data.serviceRatings)
      })
      .catch(() => {
        ratingsRequest = null
      })
  }

  return ratingsRequest
}

function useEntityRating(type, id) {
  return ratingsState[type][id] || null
}

export { useRatingTargets, useRatingsLoad, useEntityRating }
