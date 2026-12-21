<template>
  <span
    v-if="props.rating && props.rating.reviewCount"
    class="am-rating"
    :class="`am-rating--${props.variant}`"
    role="img"
    :aria-label="ariaLabel"
  >
    <span class="am-rating__stars" aria-hidden="true">
      <template v-if="props.variant === 'full'">
        <span class="am-rating__stars-base">★★★★★</span>
        <span class="am-rating__stars-fill" :style="{ width: fillWidth }">★★★★★</span>
      </template>
      <span v-else class="am-rating__stars-single">★</span>
    </span>
    <span class="am-rating__value" aria-hidden="true">{{ formattedAverage }}</span>
    <span class="am-rating__count" aria-hidden="true">{{ countText }}</span>
  </span>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  rating: {
    type: Object,
    default: null,
  },
  // compact - one star, used in dropdowns and cards; full - five stars, used in detail views
  variant: {
    type: String,
    default: 'compact',
  },
  labels: {
    type: Object,
    default: () => ({}),
  },
})

const locale = document.documentElement.lang || undefined

function formatAverage(value) {
  try {
    return new Intl.NumberFormat(locale, {
      minimumFractionDigits: 1,
      maximumFractionDigits: 1,
    }).format(value)
  } catch (e) {
    return Number(value).toFixed(1)
  }
}

let formattedAverage = computed(() => formatAverage(props.rating.averageRating))

let fillWidth = computed(
  () => `${Math.min(100, Math.max(0, (props.rating.averageRating / 5) * 100))}%`,
)

let countLabel = computed(() =>
  props.rating.reviewCount === 1
    ? props.labels.rating_review || 'review'
    : props.labels.rating_reviews || 'reviews',
)

let countText = computed(() =>
  props.variant === 'full'
    ? `(${props.rating.reviewCount} ${countLabel.value})`
    : `(${props.rating.reviewCount})`,
)

let ariaLabel = computed(
  () =>
    `${formattedAverage.value} ${props.labels.rating_out_of_five || 'out of 5'}, ${props.rating.reviewCount} ${countLabel.value}`,
)
</script>

<style lang="scss">
@mixin am-rating-summary {
  .am-rating {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    flex: 0 0 auto;
    font-size: 13px;
    font-weight: 500;
    line-height: 1.38462;
    white-space: nowrap;

    &__stars {
      position: relative;
      display: inline-flex;
      line-height: 1;
      letter-spacing: 1px;
      color: #ffc107;

      &-base {
        color: var(--am-c-inp-border, #d1d5d7);
      }

      &-fill {
        position: absolute;
        top: 0;
        left: 0;
        overflow: hidden;
        white-space: nowrap;
        color: #ffc107;
      }
    }

    &__value {
      font-size: inherit;
    }

    &__count {
      font-size: inherit;
      font-weight: 400;
      opacity: 0.7;
    }

    &--full {
      font-size: 14px;

      .am-rating__stars {
        font-size: 15px;
      }
    }
  }
}

// Dialogs appended to the body
@include am-rating-summary;

.amelia-v2-booking #amelia-container {
  @include am-rating-summary;
}

#amelia-app-backend-new #amelia-container {
  @include am-rating-summary;
}
</style>
