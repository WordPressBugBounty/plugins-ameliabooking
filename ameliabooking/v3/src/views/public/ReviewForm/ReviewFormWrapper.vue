<template>
  <div class="am-review-form">
    <div v-if="loading" class="am-review-form__loading">
      {{ amLabels.review_form_loading }}
    </div>

    <div v-else-if="isUnrecoverableError" class="am-review-form__error">
      <h2 class="am-review-form__heading">{{ errorMessage }}</h2>
    </div>

    <div v-else-if="isLoadError" class="am-review-form__error">
      <p class="am-review-form__heading">{{ errorMessage }}</p>
      <button type="button" class="am-review-form__submit" @click="loadContext">
        {{ amLabels.review_form_retry }}
      </button>
    </div>

    <template v-else-if="isSubmitted">
      <div class="am-review-form__thank-you">
        <h2 class="am-review-form__heading">{{ amLabels.review_form_thank_you_title }}</h2>

        <div class="am-review-form__stars am-review-form__stars--readonly">
          <span
            v-for="star in 5"
            :key="star"
            class="am-review-form__star"
            :class="{ 'am-review-form__star--active': star <= submittedRating }"
            >★</span
          >
        </div>

        <p v-if="submittedReview" class="am-review-form__review-text">{{ submittedReview }}</p>

        <a :href="bookingUrl" class="am-review-form__link">{{
          amLabels.review_form_book_another
        }}</a>
      </div>
    </template>

    <template v-else>
      <div class="am-review-form__context">
        <div class="am-review-form__avatar" :style="avatarStyle">
          <span v-if="!employee.pictureThumbPath">{{ employeeInitials }}</span>
        </div>
        <div class="am-review-form__context-info">
          <strong>{{ employeeName }}</strong>
          <div>{{ context.serviceName }}</div>
          <div>{{ context.appointmentDate }}</div>
        </div>
      </div>

      <div
        class="am-review-form__inline-error"
        :class="{ 'am-review-form__inline-error--visible': errorMessage }"
        role="alert"
        aria-atomic="true"
      >
        {{ errorMessage }}
      </div>

      <div class="am-review-form__section">
        <span id="am-review-rating-label" class="am-review-form__label">
          {{ amLabels.review_form_rating_label }}
        </span>
        <div
          class="am-review-form__stars"
          role="radiogroup"
          aria-labelledby="am-review-rating-label"
        >
          <button
            v-for="star in 5"
            :key="star"
            :ref="(el) => setRatingButtonRef(el, star)"
            type="button"
            role="radio"
            :tabindex="star === tabbableRating ? 0 : -1"
            :aria-checked="star === selectedRating"
            class="am-review-form__star-btn"
            :class="{ 'am-review-form__star--active': star <= (hoverRating || selectedRating) }"
            :aria-label="`${star} / 5`"
            @mouseenter="hoverRating = star"
            @mouseleave="hoverRating = 0"
            @click="selectedRating = star"
            @keydown="onRatingKeydown($event, star)"
          >
            ★
          </button>
        </div>
      </div>

      <div class="am-review-form__section">
        <label class="am-review-form__label" for="am-review-text">
          {{ amLabels.review_form_review_label }}
          <span v-if="writtenReviewRequired" class="am-review-form__required" aria-hidden="true">
            *
          </span>
          <span v-else class="am-review-form__optional">
            ({{ amLabels.review_form_review_optional }})
          </span>
        </label>
        <textarea
          id="am-review-text"
          v-model="reviewText"
          :aria-required="writtenReviewRequired"
          class="am-review-form__textarea"
          rows="4"
          :placeholder="amLabels.review_form_review_placeholder"
        />
      </div>

      <button
        type="button"
        class="am-review-form__submit"
        :disabled="!selectedRating || submitting"
        @click="submitReview"
      >
        {{ amLabels.review_form_submit }}
      </button>
    </template>
  </div>
</template>

<script setup>
import { computed, inject, nextTick, onMounted, ref } from 'vue'
import httpClient from '../../../plugins/axios.js'

const amLabels = inject('labels')
const token = window.ameliaReviewFormData?.token || ''

const loading = ref(true)
const submitting = ref(false)
const errorMessage = ref('')
const isUnrecoverableError = ref(false)
const isLoadError = ref(false)
const ratingButtonRefs = ref({})
const context = ref(null)

const setRatingButtonRef = (el, star) => {
  if (el) {
    ratingButtonRefs.value[star] = el
  } else {
    delete ratingButtonRefs.value[star]
  }
}
const selectedRating = ref(0)
const hoverRating = ref(0)
const reviewText = ref('')
const isSubmitted = ref(false)
const submittedRating = ref(0)
const submittedReview = ref('')
const bookingUrl = ref('/')

const employee = computed(
  () =>
    context.value?.employee || {
      fullName: '',
      firstName: '',
      lastName: '',
      pictureThumbPath: null,
    },
)

const writtenReviewRequired = computed(() => !!context.value?.writtenReviewRequired)

const tabbableRating = computed(() => selectedRating.value || 1)

const onRatingKeydown = (event, star) => {
  const key = event.key

  if (!['ArrowRight', 'ArrowLeft', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(key)) {
    return
  }

  event.preventDefault()

  let next = star

  if (key === 'ArrowRight' || key === 'ArrowDown') {
    next = star === 5 ? 1 : star + 1
  }

  if (key === 'ArrowLeft' || key === 'ArrowUp') {
    next = star === 1 ? 5 : star - 1
  }

  if (key === 'Home') {
    next = 1
  }

  if (key === 'End') {
    next = 5
  }

  selectedRating.value = next
  nextTick(() => ratingButtonRefs.value[next]?.focus())
}

// SensitiveDataService strips provider fields outside its allowlist (fullName included) from payloads
// sent to guests, so the name is built from the first and last name that survive the filter.
const employeeName = computed(() => {
  return [employee.value.firstName, employee.value.lastName].filter(Boolean).join(' ')
})

const employeeInitials = computed(() => {
  const first = (employee.value.firstName || '').charAt(0)
  const last = (employee.value.lastName || '').charAt(0)

  return `${first}${last}`.toUpperCase()
})

const avatarStyle = computed(() => {
  if (employee.value.pictureThumbPath) {
    return { backgroundImage: `url(${employee.value.pictureThumbPath})` }
  }

  return {}
})

const setUnrecoverableError = (message) => {
  errorMessage.value = message
  isUnrecoverableError.value = true
}

const loadContext = async () => {
  loading.value = true
  errorMessage.value = ''
  isUnrecoverableError.value = false
  isLoadError.value = false

  try {
    const response = await httpClient.get(`/reviews/public/${token}`)
    const data = response?.data?.data

    if (!data) {
      isLoadError.value = true
      errorMessage.value = amLabels.review_form_load_error
      return
    }

    if (data.status === 'unavailable') {
      setUnrecoverableError(amLabels.review_form_unavailable)
      return
    }

    if (data.status === 'invalid') {
      setUnrecoverableError(amLabels.review_form_invalid_link)
      return
    }

    bookingUrl.value = data.bookingUrl || '/'

    if (data.status === 'used') {
      setUnrecoverableError(amLabels.review_form_already_used || amLabels.review_form_invalid_link)
      return
    }

    context.value = data
  } catch {
    isLoadError.value = true
    errorMessage.value = amLabels.review_form_load_error
  } finally {
    loading.value = false
  }
}

const submitReview = async () => {
  if (!selectedRating.value || submitting.value) {
    return
  }

  if (writtenReviewRequired.value && !reviewText.value.trim()) {
    errorMessage.value = amLabels.review_form_review_required
    return
  }

  submitting.value = true
  errorMessage.value = ''

  try {
    const response = await httpClient.post(`/reviews/public/${token}`, {
      rating: selectedRating.value,
      review: reviewText.value.trim() || null,
    })

    const data = response?.data?.data

    isSubmitted.value = true
    submittedRating.value = data?.rating || selectedRating.value
    submittedReview.value = data?.review || reviewText.value.trim()
  } catch (error) {
    if (error?.response?.data?.data?.status === 'unavailable') {
      setUnrecoverableError(amLabels.review_form_unavailable)
      return
    }

    errorMessage.value = error?.response?.data?.message || amLabels.review_form_submit_error
  } finally {
    submitting.value = false
  }
}

onMounted(() => {
  loadContext()
})
</script>

<style scoped>
.am-review-form {
  max-width: 560px;
  margin: 40px auto;
  padding: 32px;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #ffffff;
  font-family: Arial, sans-serif;
  color: #334155;
}

.am-review-form__loading,
.am-review-form__error {
  text-align: center;
}

.am-review-form__inline-error {
  margin: 0;
  padding: 0;
  border-radius: 8px;
  color: #b91c1c;
  font-size: 14px;
}

.am-review-form__inline-error--visible {
  margin-bottom: 16px;
  padding: 12px;
  background: #fef2f2;
}

.am-review-form__heading {
  margin: 0 0 16px;
  font-size: 24px;
  font-weight: 700;
}

.am-review-form__context {
  display: flex;
  gap: 16px;
  margin-bottom: 24px;
}

.am-review-form__avatar {
  width: 56px;
  height: 56px;
  border-radius: 50%;
  background-color: #1a84ee;
  background-size: cover;
  background-position: center;
  color: #ffffff;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
  flex-shrink: 0;
}

.am-review-form__context-info strong {
  display: block;
  margin-bottom: 4px;
}

.am-review-form__section {
  margin-bottom: 20px;
}

.am-review-form__label {
  display: block;
  margin-bottom: 8px;
  font-weight: 600;
}

.am-review-form__optional {
  font-weight: 400;
  color: #64748b;
}

.am-review-form__required {
  color: #b91c1c;
}

.am-review-form__stars {
  display: flex;
  gap: 4px;
}

.am-review-form__star-btn {
  border: none;
  background: transparent;
  font-size: 32px;
  line-height: 1;
  color: #cbd5e1;
  cursor: pointer;
  padding: 0;
  border-radius: 4px;
}

.am-review-form__star-btn:focus-visible {
  outline: 2px solid #1a84ee;
  outline-offset: 2px;
}

.am-review-form__star {
  color: #cbd5e1;
}

.am-review-form__star--active {
  color: #ffc107;
}

.am-review-form__stars--readonly .am-review-form__star {
  font-size: 28px;
}

.am-review-form__textarea {
  width: 100%;
  box-sizing: border-box;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  padding: 12px;
  font: inherit;
  resize: vertical;
}

.am-review-form__submit {
  width: 100%;
  border: none;
  border-radius: 8px;
  padding: 12px 16px;
  background: #1a84ee;
  color: #ffffff;
  font-size: 16px;
  font-weight: 600;
  cursor: pointer;
}

.am-review-form__submit:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.am-review-form__review-text {
  margin: 16px 0;
  white-space: pre-wrap;
}

.am-review-form__link {
  display: inline-block;
  margin-top: 8px;
  color: #1a84ee;
  text-decoration: none;
  font-weight: 600;
}
</style>
