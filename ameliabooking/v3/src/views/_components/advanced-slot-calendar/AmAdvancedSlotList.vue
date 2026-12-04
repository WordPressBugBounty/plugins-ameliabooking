<template>
  <div class="am-advsc__list" :class="{ 'am-advsc__list-mobile': props.mobile }">
    <!-- Day -->
    <div
      v-for="day in listDays"
      :key="day.date"
      class="am-advsc__list-day"
      :class="{ 'am-advsc__list-day-selected': day.date === props.selectedDate }"
    >
      <div class="am-advsc__list-day-title">
        <template v-if="day.title.day">
          {{ day.title.day }}
          <span class="am-advsc__list-day-date">· {{ day.title.date }}</span>
        </template>
        <template v-else>{{ day.title.date }}</template>
      </div>

      <div class="am-advsc__list-day-slots" role="group" :aria-label="day.label">
        <div
          v-for="slot in day.slots"
          :key="(slot.waiting ? 'wl-' : 'std-') + slot.time"
          class="am-advsc__list-slot"
          :class="slotClasses(day.date, slot)"
          role="button"
          :tabindex="slot.busy ? -1 : 0"
          :aria-pressed="isSelected(day.date, slot)"
          :aria-disabled="slot.busy"
          @click="selectSlot(day.date, slot)"
          @keydown.enter.prevent="selectSlot(day.date, slot)"
          @keydown.space.prevent="selectSlot(day.date, slot)"
        >
          <span class="am-advsc__list-slot-time">{{ slotTime(slot) }}</span>
          <span v-if="slotPrice(day.date, slot) !== null" class="am-advsc__list-slot-price">
            {{ useFormattedPrice(slotPrice(day.date, slot)) }}
          </span>
          <span
            v-if="slot.waiting && props.showPeopleWaiting"
            class="am-advsc__list-slot-tag am-icon-clock"
          >
            {{ `${props.labelWaitingList} (${slot.peopleWaiting})` }}
          </span>
        </div>
      </div>
    </div>
    <!-- /Day -->

    <!-- No Free Slots In The Loaded Weeks -->
    <div v-if="props.emptyWeeks" class="am-advsc__list-empty" role="status" aria-live="polite">
      <span class="am-advsc__list-empty-icon am-icon-calendar" aria-hidden="true"></span>
      <span class="am-advsc__list-empty-title">
        {{ (props.labels.noAvailableDates || '').replace('{weeks}', props.emptyWeeks) }}
      </span>
      <span v-if="props.canLoadMore" class="am-advsc__list-empty-text">
        {{ props.labels.checkNextWeeks }}
      </span>
    </div>
    <!-- /No Free Slots In The Loaded Weeks -->

    <!-- More Dates Skeleton -->
    <AmAdvancedSlotListSkeleton v-if="props.loadingMore" />
    <!-- /More Dates Skeleton -->

    <!-- More Dates -->
    <div v-if="props.canLoadMore" class="am-advsc__list-more">
      <AmButton
        category="secondary"
        type="plain"
        size="small"
        prefix="arrow-down"
        :loading="props.loadingMore"
        @click="emits('more')"
      >
        {{ props.labels.moreDates }}
      </AmButton>
    </div>
    <!-- /More Dates -->
  </div>
</template>

<script setup>
import AmButton from '../button/AmButton.vue'
import AmAdvancedSlotListSkeleton from './AmAdvancedSlotListSkeleton.vue'

import { computed } from 'vue'

import { getFrontedFormattedTime, addSeconds } from '../../../assets/js/common/date'
import { useFormattedPrice } from '../../../assets/js/common/formatting'
import { useListDayTitle } from '../../../assets/js/common/calendarView'

const props = defineProps({
  // [{ date, slots: [{ time, waiting, busy, peopleWaiting }] }]
  days: {
    type: Array,
    default: () => [],
  },
  selectedDate: {
    type: String,
    default: '',
  },
  selectedTime: {
    type: String,
    default: '',
  },
  endTime: {
    type: Boolean,
    default: true,
  },
  slotDuration: {
    type: Number,
    default: 0,
  },
  periodPricing: {
    type: Object,
    default: () => {},
  },
  showSlotPricing: {
    type: Boolean,
    default: false,
  },
  showPeopleWaiting: {
    type: Boolean,
    default: true,
  },
  labelWaitingList: {
    type: String,
    default: '',
  },
  labels: {
    type: Object,
    default: () => ({}),
  },
  canLoadMore: {
    type: Boolean,
    default: false,
  },
  loadingMore: {
    type: Boolean,
    default: false,
  },
  // weeks loaded in a row without free dates, 0 hides the message
  emptyWeeks: {
    type: Number,
    default: 0,
  },
  mobile: {
    type: Boolean,
    default: false,
  },
})

const emits = defineEmits(['select', 'more'])

// Days with their title, "Today · Wed, Nov 25"
let listDays = computed(() =>
  props.days.map((day) => {
    let title = useListDayTitle(day.date, props.labels.today, props.labels.tomorrow)

    return {
      ...day,
      title: title,
      label: title.day ? title.day + ' · ' + title.date : title.date,
    }
  }),
)

function slotPricing(date, time) {
  let dates = props.periodPricing ? props.periodPricing.dates : null

  return dates && date in dates && time in dates[date].slots ? dates[date].slots[time] : null
}

function slotPrice(date, slot) {
  let pricing = props.showSlotPricing ? slotPricing(date, slot.time) : null

  return pricing && pricing.price !== null ? pricing.price : null
}

function isSelected(date, slot) {
  return !slot.busy && date === props.selectedDate && slot.time === props.selectedTime
}

function slotClasses(date, slot) {
  let pricing = slotPricing(date, slot.time)

  return {
    'am-advsc__list-slot-selected': isSelected(date, slot),
    'am-advsc__list-slot-low': !!pricing && pricing.type === 'low',
    'am-advsc__list-slot-high': !!pricing && pricing.type === 'high',
    'am-advsc__list-slot-busy': slot.busy,
    'am-advsc__list-slot-waiting': slot.waiting,
    'am-advsc__list-slot-priced': slotPrice(date, slot) !== null,
  }
}

function slotTime(slot) {
  return (
    getFrontedFormattedTime(slot.time) +
    (props.endTime
      ? ' - ' + getFrontedFormattedTime(addSeconds(slot.time, props.slotDuration))
      : '')
  )
}

function selectSlot(date, slot) {
  if (slot.busy) {
    return
  }

  emits('select', date, slot)
}
</script>

<script>
export default {
  name: 'AmAdvancedSlotList',
}
</script>

<style lang="scss">
@mixin am-advsc-list-block {
  .am-advsc__list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 24px;

    &-day {
      display: flex;
      flex-direction: column;
      gap: 8px;
      padding: 10px 12px 12px;
      border: 1px solid var(--am-c-advsc-bgr-op10);
      border-radius: 6px;

      &-selected {
        border-color: var(--am-c-cal-init-op60);
      }

      &-title {
        font-size: 15px;
        font-weight: 500;
        line-height: 1.4;
        color: var(--am-c-advsc-text);
      }

      // The date after "Today" / "Tomorrow"
      &-date {
        font-weight: 400;
        opacity: 0.7;
      }

      &-slots {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
      }
    }

    &-slot {
      --am-c-advsc-list-slot-bgr: var(--am-c-cal-init-op10);
      --am-c-advsc-list-slot-border: var(--am-c-cal-init-op60);
      --am-c-advsc-list-slot-text: var(--am-c-cal-init-text);
      display: inline-flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: center;
      gap: 0 8px;
      min-width: 88px;
      font-size: 14px;
      font-weight: 400;
      line-height: 1.4;
      color: var(--am-c-advsc-list-slot-text);
      background-color: var(--am-c-advsc-list-slot-bgr);
      border: 1px solid var(--am-c-advsc-list-slot-border);
      border-radius: 4px;
      padding: 5px 10px;
      cursor: pointer;
      transition: background-color 0.2s ease-in-out;

      &:hover {
        --am-c-advsc-list-slot-bgr: var(--am-c-cal-init-op20);
        --am-c-advsc-list-slot-border: var(--am-c-cal-init);
      }

      &:focus-visible {
        outline: 2px solid var(--am-c-cal-selected);
        outline-offset: 1px;
      }

      &-low {
        --am-c-advsc-list-slot-bgr: var(--am-c-cal-low-op10);
        --am-c-advsc-list-slot-border: var(--am-c-cal-low-op60);
        --am-c-advsc-list-slot-text: var(--am-c-cal-low-text);

        &:hover {
          --am-c-advsc-list-slot-bgr: var(--am-c-cal-low-op30);
        }
      }

      &-high {
        --am-c-advsc-list-slot-bgr: var(--am-c-cal-high-op10);
        --am-c-advsc-list-slot-border: var(--am-c-cal-high-op60);
        --am-c-advsc-list-slot-text: var(--am-c-cal-high-text);

        &:hover {
          --am-c-advsc-list-slot-bgr: var(--am-c-cal-high-op30);
        }
      }

      &-waiting {
        --am-c-advsc-list-slot-bgr: var(--am-c-cal-waiting);
        --am-c-advsc-list-slot-border: var(--am-c-cal-waiting-op40);
        --am-c-advsc-list-slot-text: var(--am-c-cal-waiting-text);
        flex-direction: column;
        gap: 0;
      }

      // Waiting list tag with the number of people waiting
      &-tag {
        display: flex;
        align-items: center;
        gap: 2px;
        font-size: 10px;
        line-height: 1.2;
        text-transform: lowercase;
      }

      &-busy {
        --am-c-advsc-list-slot-bgr: var(--am-c-cal-disabled-op10);
        --am-c-advsc-list-slot-border: transparent;
        --am-c-advsc-list-slot-text: var(--am-c-cal-disabled-text);
        cursor: not-allowed;

        &:hover {
          --am-c-advsc-list-slot-bgr: var(--am-c-cal-disabled-op10);
          --am-c-advsc-list-slot-border: transparent;
        }
      }

      &-selected,
      &-selected:hover {
        --am-c-advsc-list-slot-bgr: var(--am-c-cal-selected);
        --am-c-advsc-list-slot-border: var(--am-c-cal-selected);
        --am-c-advsc-list-slot-text: var(--am-c-cal-selected-text);
      }

      &-price {
        font-weight: 500;
      }
    }

    // No free slots in the loaded weeks
    &-empty {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
      text-align: center;
      color: var(--am-c-advsc-text);
      padding: 24px 0 8px;

      &-icon {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 48px;
        height: 48px;
        font-size: 40px;
        color: var(--am-c-cal-init-text);
        background-color: var(--am-c-cal-init-op10);
        border-radius: 12px;
        margin-bottom: 8px;
      }

      &-title {
        font-size: 16px;
        font-weight: 500;
        line-height: 1.4;
      }

      &-text {
        font-size: 14px;
        line-height: 1.4;
        opacity: 0.7;
      }
    }

    & > .el-skeleton {
      padding: 0;
    }

    &-more {
      display: flex;
      justify-content: center;
      padding-top: 4px;
    }

    &-mobile {
      .am-advsc__list-day {
        padding: 8px 10px 10px;
      }

      .am-advsc__list-slot {
        min-width: 76px;
        font-size: 13px;
        padding: 4px 8px;
      }
    }
  }
}

.amelia-v2-booking #amelia-container {
  @include am-advsc-list-block;
}

#amelia-app-backend-new {
  @include am-advsc-list-block;
}
</style>
