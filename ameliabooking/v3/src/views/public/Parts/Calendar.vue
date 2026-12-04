<template>
  <div
    v-if="!calendarSlotsLoading"
    class="am-fs-dt__calendar"
    @pointerdown.capture="onCalendarPointerDown"
    @click.capture="onCalendarClick"
  >
    <AmAdvancedSlotCalendar
      :id="props.id"
      :slots="calendarEvents"
      :calendar-minimum-date="calendarMinimumDate"
      :calendar-maximum-date="calendarMaximumDate"
      :not-multiple="props.notMultiple"
      :end-time="props.endTime"
      :time-zone="props.timeZone"
      :show-busy-slots="props.showBusySlots"
      :show-calendar-date-busyness="props.showCalendarDateBusyness"
      :show-estimated-pricing="props.showEstimatedPricing"
      :show-indicator-pricing="props.showIndicatorPricing"
      :show-slot-pricing="props.showSlotPricing"
      :show-people-waiting="props.showPeopleWaiting"
      :nested-item="nested"
      :label-slots-selected="props.labelSlotsSelected"
      :label-waiting-list="props.labelWaitingList"
      :busyness="busyness"
      :date="keepsViewSelection ? calendarEventDate : props.date"
      :service-id="props.serviceId"
      :tax-visibility="props.taxVisibility"
      :tax-label="props.taxLabel"
      :tax-label-incl="props.taxLabelIncl"
      :period-pricing="periodPricing"
      :view="activeView"
      :view-switch="props.showListView"
      :view-labels="props.viewLabels"
      @selected-date="setSelectedDate"
      @selected-time="setSelectedTime"
      @changed-month="changeMonth"
      @rendered-month="renderedMonth"
      @unselect-date="unselectDate"
      @selected-duration="setSelectedDuration"
      @waiting-list-slot="setWaitingListSlot"
      @change-view="changeView"
      @more-dates="loadMoreDates"
    ></AmAdvancedSlotCalendar>
  </div>

  <!-- List Skeleton -->
  <div
    v-else-if="isListView"
    class="am-advsc__list"
    :class="{ 'am-advsc__list-mobile': listSkeletonMobile }"
  >
    <AmAdvancedSlotListSkeleton />
  </div>
  <!-- /List Skeleton -->

  <!-- Skeleton -->
  <el-skeleton
    v-else
    animated
    class="am-skeleton-slots"
    :class="checkScreen ? 'am-skeleton-slots-mobile' : ''"
  >
    <template #template>
      <div class="am-skeleton-slots-filters">
        <el-skeleton-item v-for="item in new Array(4)" :key="item" variant="text" />
      </div>
      <div class="am-skeleton-slots-weekdays">
        <el-skeleton-item v-for="item in new Array(7)" :key="item" variant="text" />
      </div>
      <div class="am-skeleton-slots-days">
        <el-skeleton-item v-for="item in new Array(42)" :key="item" variant="text" />
      </div>
    </template>
  </el-skeleton>
  <!-- /Skeleton -->
</template>

<script setup>
// * Import from Vue
import { ref, provide, inject, computed, nextTick } from 'vue'

// * Import from vuex
import { useStore } from 'vuex'

// * Import Libraries
import moment from 'moment'

//  * Dedicated component
import AmAdvancedSlotCalendar from '../../_components/advanced-slot-calendar/AmAdvancedSlotCalendar'
import AmAdvancedSlotListSkeleton from '../../_components/advanced-slot-calendar/AmAdvancedSlotListSkeleton.vue'

// * Composables
import { useCartHasItems, useCartItem, useCartStep } from '../../../assets/js/public/cart.js'
import { useCalendarEvents, useDuration } from '../../../assets/js/common/appointments.js'
import { useAppointmentSlots, useSlotsPricing } from '../../../assets/js/public/slots'
import {
  CALENDAR_PERIOD_WEEKS,
  useCalendarPeriodWeeks,
} from '../../../assets/js/common/calendarView'
import { useSortedDateStrings } from '../../../assets/js/common/helper'

// * Plugin Licence
let licence = inject('licence')

// * Component props
const props = defineProps({
  slotsParams: {
    type: Object,
    default: () => {},
  },
  id: {
    type: Number,
    default: 0,
  },
  serviceId: {
    type: Number,
    default: 0,
  },
  date: {
    type: String,
    default: '',
  },
  loadCounter: {
    type: Number,
    default: 0,
  },
  preselectSlot: {
    type: Boolean,
    default: false,
  },
  notMultiple: {
    type: Boolean,
    default: true,
  },
  endTime: {
    type: Boolean,
    default: true,
  },
  timeZone: {
    type: Boolean,
    default: true,
  },
  labelSlotsSelected: {
    type: String,
    default: '',
  },
  labelWaitingList: {
    type: String,
    default: '',
  },
  fetchedSlots: {
    type: Object,
    default: () => {},
  },
  inCollapse: {
    type: Boolean,
    default: false,
  },
  showBusySlots: {
    type: Boolean,
    default: false,
  },
  showCalendarDateBusyness: {
    type: Boolean,
    default: true,
  },
  showEstimatedPricing: {
    type: Boolean,
    default: false,
  },
  showIndicatorPricing: {
    type: Boolean,
    default: false,
  },
  showPeopleWaiting: {
    type: Boolean,
    default: true,
  },
  showSlotPricing: {
    type: Boolean,
    default: false,
  },
  isPackage: {
    type: Boolean,
    default: false,
  },
  taxVisibility: {
    type: Boolean,
    default: false,
  },
  taxLabel: {
    type: String,
    default: '',
  },
  taxLabelIncl: {
    type: String,
    default: '',
  },
  disableWaitingList: {
    type: Boolean,
    default: false,
  },
  // the Step-by-step "Show list view" option: List view first, with the Month / List switch
  showListView: {
    type: Boolean,
    default: false,
  },
  viewLabels: {
    type: Object,
    default: () => ({}),
  },
})

const emits = defineEmits(['loadingSlots'])

let nested = computed(() => {
  return {
    inCollapse: props.inCollapse,
  }
})

const store = useStore()

let searchStart = ref(null)

let searchEnd = ref(null)

let selectedYearMonth = ref('')

// * Calendar view - with the List view shown, the customer can switch to the Month view and back
let activeView = ref(props.showListView ? 'list' : 'month')

let isListView = computed(() => activeView.value === 'list')

// A switch to the other view kept a selection that the form does not return (rescheduling always
// returns the booked date), so the Month view marks the kept date until a load applies the form's one
let keepsViewSelection = ref(false)

// * List view - the loaded weeks, merged with every "More dates" load
let listPeriod = ref(null)

let listData = ref({ slots: {}, occupied: {}, waitingListSlots: {}, busyness: {} })

let listLoadId = 0

let calendarListState = ref({
  canLoadMore: false,
  loadingMore: false,
  weeks: CALENDAR_PERIOD_WEEKS,
  emptyWeeks: 0,
})

function loadSlots(customCallback) {
  let range = useRange(store)

  if (range) {
    searchStart.value = range.start

    searchEnd.value = range.end
  }

  getSlots(customCallback)
}

watch(
  () => props.loadCounter,
  () => {
    loadSlots(() => {})
  },
)

let cWidth = inject('containerWidth', 0)

let checkScreen = computed(() => cWidth.value < 560 || cWidth.value - 240 < 520)

let listSkeletonMobile = computed(
  () => cWidth.value < 560 || (cWidth.value > 560 && cWidth.value < 640),
)

let busyness = computed(() => store.getters['booking/getBusyness'])

/*****************
 * Calendar Data *
 ****************/

let calendarMinimumDate = ref(null)

let calendarMaximumDate = ref(null)

let calendarSlotsLoading = ref(true)

let calendarEvents = ref([])

let calendarEventDate = ref('')

let calendarEventSlots = ref([])

let calendarEventBusySlots = ref([])

// All waiting list slots returned from backend (date->time->providers array)
let calendarWaitingListSlots = ref({})
// Waiting list times for currently selected date (array of time strings)
let calendarWaitingListTimes = ref([])

let calendarEventSlot = ref('')

let calendarStartDate = ref(null)

let calendarChangeSideBar = inject('calendarChangeSideBar')

let calendarSlotDuration = inject('calendarSlotDuration')

let calendarServiceDuration = inject('calendarServiceDuration')

let useSlotsCallback = inject('useSlotsCallback')
let useSelectedDuration = inject('useSelectedDuration')
let useSelectedDate = inject('useSelectedDate')
let useBusySlots = inject('useBusySlots')
let useSelectedTime = inject('useSelectedTime')
let useDeselectedDate = inject('useDeselectedDate')
let useRange = inject('useRange')
// Free times of a date without those the cart already takes (List view), when the form provides it
let useDateAvailableSlots = inject('useDateAvailableSlots', null)
// Cart step controls (optional injections - not needed in customer panel)
const injectedAddCartStep = inject('addCartStep', null)
const injectedRemoveCartStep = inject('removeCartStep', null)
// Steps data (to verify if CartStep exists before add/remove)
const stepsArray = inject('stepsArray', null)
// Origin key to detect context (capc = customer panel, cape = employee panel)
const originKey = inject('originKey', null)

// * List view - days with free (or waiting list) slots and their times
let calendarListDays = computed(() => {
  if (!isListView.value) {
    return []
  }

  let slots = listData.value.slots

  let waitingSlots = skipWaitingListSlots() ? {} : listData.value.waitingListSlots

  let occupied = props.showBusySlots ? listData.value.occupied : {}

  return useSortedDateStrings([...new Set([...Object.keys(slots), ...Object.keys(waitingSlots)])])
    .map((date) => {
      let freeTimes =
        date in slots
          ? useDateAvailableSlots
            ? useDateAvailableSlots(store, date)
            : Object.keys(slots[date])
          : []

      let waitingTimes =
        date in waitingSlots
          ? filterWaitingListTimes(
              date,
              Object.keys(waitingSlots[date]),
              calendarMinimumDate.value,
            ).filter((time) => !freeTimes.includes(time))
          : []

      let busyTimes =
        date in occupied
          ? Object.keys(occupied[date]).filter(
              (time) => !freeTimes.includes(time) && !waitingTimes.includes(time),
            )
          : []

      return {
        date: date,
        slots: [
          ...freeTimes.map((time) => ({ time: time, waiting: false, busy: false })),
          ...waitingTimes.map((time) => ({
            time: time,
            waiting: true,
            busy: false,
            peopleWaiting: getPeopleWaiting(waitingSlots, date, time),
          })),
          ...busyTimes.map((time) => ({ time: time, waiting: false, busy: true })),
        ].sort((a, b) => a.time.localeCompare(b.time)),
      }
    })
    .filter((day) => day.slots.some((slot) => !slot.busy))
})

function getPeopleWaiting(waitingSlots, date, time) {
  let providers = waitingSlots[date][time]

  let peopleWaiting = Array.isArray(providers) && providers.length ? Number(providers[0].w) : 0

  return Number.isFinite(peopleWaiting) ? peopleWaiting : 0
}

provide('calendarEvents', calendarEvents)

provide('calendarEventDate', calendarEventDate)

provide('calendarEventSlots', calendarEventSlots)

provide('calendarEventBusySlots', calendarEventBusySlots)

provide('calendarWaitingListTimes', calendarWaitingListTimes)

provide('calendarWaitingListSlots', calendarWaitingListSlots)

provide('calendarEventSlot', calendarEventSlot)

provide('calendarStartDate', calendarStartDate)

provide('calendarChangeSideBar', calendarChangeSideBar)

provide('calendarListDays', calendarListDays)

provide('calendarListState', calendarListState)

// Capture DOM clicks inside calendar to compare real day-number clicks vs. gap/padding
function onCalendarClick(e) {
  if (iOS()) return
  let target = e.target
  let cell =
    target && typeof target.closest === 'function'
      ? target.closest('td[data-date],td.fc-day,td.fc-daygrid-day')
      : null
  if (!cell) return

  let dateAttr = (cell.dataset && cell.dataset.date) || cell.getAttribute('data-date')
  if (!dateAttr) return

  const classList = cell.classList ? Array.from(cell.classList) : []
  const isDisabledCell = classList.some((cls) => cls && cls.toLowerCase().includes('disabled'))
  if (isDisabledCell) {
    return
  }

  // Toggle off when clicking the already selected date
  if (dateAttr === calendarEventDate.value) {
    unselectDate()
    if (typeof e.stopPropagation === 'function') e.stopPropagation()
    if (typeof e.preventDefault === 'function') e.preventDefault()
    return
  }

  // Always treat day-cell click as selecting that date
  setSelectedDate(dateAttr)
  if (typeof e.stopPropagation === 'function') e.stopPropagation()
  if (typeof e.preventDefault === 'function') e.preventDefault()
}

// Stop early pointer/mouse events from reaching the inner calendar when they would toggle unselect
function onCalendarPointerDown(e) {
  if (iOS()) return
  let target = e.target
  let cell =
    target && typeof target.closest === 'function'
      ? target.closest('td[data-date],td.fc-day,td.fc-daygrid-day')
      : null
  if (!cell) return

  const classList = cell.classList ? Array.from(cell.classList) : []
  const isDisabledCell = classList.some((cls) => cls && cls.toLowerCase().includes('disabled'))
  if (isDisabledCell) {
    return
  }
}
// iOS detection helper
function iOS() {
  return (
    ['iPad Simulator', 'iPhone Simulator', 'iPod Simulator', 'iPad', 'iPhone', 'iPod'].includes(
      navigator.platform,
    ) ||
    // iPad on iOS 13 detection
    (navigator.userAgent.includes('Mac') && 'ontouchend' in document)
  )
}
// Helper: prune waiting list times using backend minimumDateTime and current time (today)
function filterWaitingListTimes(dateStr, timesArray, minimumDateTime) {
  if (!Array.isArray(timesArray) || !timesArray.length) return []
  const todayStr = new Date().toISOString().slice(0, 10)
  let minTimeForDate = null
  if (minimumDateTime) {
    const parts = minimumDateTime.split(' ')
    if (parts.length === 2) {
      const [minDate, minTime] = parts
      if (minDate === dateStr) {
        minTimeForDate = minTime.slice(0, 5) // HH:mm
      }
    }
  }
  if (dateStr === todayStr) {
    const now = new Date()
    const nowTime = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`
    if (!minTimeForDate || nowTime.localeCompare(minTimeForDate) > 0) {
      minTimeForDate = nowTime
    }
  }
  let filtered = timesArray
  if (minTimeForDate) {
    filtered = filtered.filter((t) => t.localeCompare(minTimeForDate) > 0)
  }
  return filtered.sort((a, b) => a.localeCompare(b))
}

/*********
 * Other *
 ********/

let periodPricing = ref({})

function setSelectedDuration(value) {
  store.commit('booking/setBookingDuration', value)

  let cartItem = useCartItem(store)

  let service = store.getters['entities/getService'](cartItem.serviceId)

  let extrasIds = store.getters['booking/getSelectedExtras'].map((i) => i.extraId)

  calendarSlotDuration.value = useDuration(
    value,
    service.extras.filter((i) => extrasIds.includes(i.id)),
  )

  calendarServiceDuration.value = value

  // With no month or date chosen, search forward like the first load instead of only the
  // rendered grid, so a jump to the first available month gets that whole month's slots
  if (!selectedYearMonth.value && !calendarEventDate.value) {
    searchStart.value = null

    searchEnd.value = null
  }

  nextTick(() => {
    getSlots(() => {})
  })
}

function setSelectedDate(value) {
  calendarEventSlots.value = useSelectedDate(store, value, {
    start: searchStart.value,
    end: searchEnd.value,
  })

  calendarEventBusySlots.value = useBusySlots(store)

  // Derive waiting list times for the selected date
  if (!skipWaitingListSlots() && value && value in calendarWaitingListSlots.value) {
    calendarWaitingListTimes.value = filterWaitingListTimes(
      value,
      Object.keys(calendarWaitingListSlots.value[value] || {}),
      calendarMinimumDate.value,
    )
  } else {
    calendarWaitingListTimes.value = []
  }

  if (props.preselectSlot && calendarEventSlots.value.length) {
    setSelectedTime(calendarEventSlots.value[0])
  }

  calendarEventDate.value = value
}

function setSelectedTime(value) {
  useSelectedTime(store, value)

  calendarEventSlot.value = value
}

function setWaitingListSlot(isWaiting, peopleWaiting, providerId = null) {
  store.commit('appointmentWaitingListOptions/setIsWaitingListSlot', !!isWaiting)
  store.commit('appointmentWaitingListOptions/setPeopleWaiting', peopleWaiting)
  store.commit('appointmentWaitingListOptions/setSelectedProviderId', providerId)
  // Determine if CartStep currently present
  let hasCartStep = false
  if (stepsArray && Array.isArray(stepsArray.value)) {
    hasCartStep = stepsArray.value.some((s) => s && s.name === 'CartStep')
  }
  if (isWaiting) {
    // Remove cart step only if it exists
    if (
      hasCartStep &&
      injectedRemoveCartStep &&
      typeof injectedRemoveCartStep.removeCartStep === 'function'
    ) {
      injectedRemoveCartStep.removeCartStep()
    }
  } else {
    // Re-add cart step only if missing and cart feature enabled
    if (
      !props.disableWaitingList &&
      !props.isPackage &&
      !hasCartStep &&
      useCartStep(store) &&
      injectedAddCartStep &&
      typeof injectedAddCartStep.addCartStep === 'function'
    ) {
      injectedAddCartStep.addCartStep()
      // Retry once on next tick in case steps array mutates asynchronously
      nextTick(() => {
        let existsAfter =
          stepsArray &&
          Array.isArray(stepsArray.value) &&
          stepsArray.value.some((s) => s && s.name === 'CartStep')
        if (!existsAfter) {
          if (useCartStep(store)) {
            injectedAddCartStep.addCartStep()
          }
        }
      })
    }
  }
}

// Skip waiting list slots for: recurring / cart / package / customer panel (capc)
function skipWaitingListSlots() {
  return (
    props.disableWaitingList ||
    props.isPackage ||
    useCartHasItems(store) ||
    (originKey && originKey.value === 'capc')
  )
}

// Waiting list times of the selected date, none where the waiting list is not offered
function getSelectedDateWaitingListTimes(minimumDateTime) {
  if (skipWaitingListSlots()) {
    return []
  }

  const selectedDate = store.getters['booking/getMultipleAppointmentsDate']

  return selectedDate && calendarWaitingListSlots.value[selectedDate]
    ? filterWaitingListTimes(
        selectedDate,
        Object.keys(calendarWaitingListSlots.value[selectedDate]),
        minimumDateTime,
      )
    : []
}

// Checks a kept waiting list selection against reloaded slots, as selecting the time again would
function refreshWaitingListSelection() {
  const selectedTime = store.getters['booking/getMultipleAppointmentsTime']

  // The time was cleared or is a free slot now, so the regular steps come back
  if (!calendarWaitingListTimes.value.includes(selectedTime)) {
    setWaitingListSlot(false)

    return
  }

  const providers =
    calendarWaitingListSlots.value[store.getters['booking/getMultipleAppointmentsDate']][
      selectedTime
    ]

  const providerId =
    store.getters['appointmentWaitingListOptions/getWaitingListOptions'].selectedProviderId

  // Listed providers are fully booked and have waiting list room, so the chosen one stays while listed
  const provider = providers.find((p) => p.e === providerId) || providers[0]

  setWaitingListSlot(true, Number(provider.w) || 0, provider.e)
}

function unselectDate() {
  useDeselectedDate(store)

  calendarEventSlots.value = []

  calendarEventSlot.value = ''

  calendarEventDate.value = ''

  calendarEventBusySlots.value = []

  calendarWaitingListTimes.value = []
}

function changeMonth(yearMonth) {
  selectedYearMonth.value = yearMonth

  getSlots(() => {})
}

function renderedMonth(data) {
  searchStart.value = data.start

  searchEnd.value = data.end
}

function changeView(view) {
  if (activeView.value === view) {
    return
  }

  activeView.value = view

  // drop the list loads that are still on the way
  listLoadId++

  listPeriod.value = null

  listData.value = { slots: {}, occupied: {}, waitingListSlots: {}, busyness: {} }

  calendarListState.value = {
    canLoadMore: false,
    loadingMore: false,
    weeks: CALENDAR_PERIOD_WEEKS,
    emptyWeeks: 0,
  }

  selectedYearMonth.value = ''

  // load the dates around the selected one, so the selection stays (List view: listSlotsParams)
  let date = calendarEventDate.value

  searchStart.value =
    date && view === 'month'
      ? moment(date, 'YYYY-MM-DD').startOf('month').subtract(6, 'days').format('YYYY-MM-DD')
      : null

  searchEnd.value =
    date && view === 'month'
      ? moment(date, 'YYYY-MM-DD').endOf('month').add(12, 'days').format('YYYY-MM-DD')
      : null

  getSlots(() => {}, false, true)
}

function loadMoreDates() {
  if (!listPeriod.value || listPeriod.value.last || calendarListState.value.loadingMore) {
    return
  }

  getSlots(() => {}, true)
}

// List view loads four weeks at a time, from the first date that can be booked. Back on the step,
// it loads again up to the end of the weeks loaded before, so the selected date is listed
function listSlotsParams(loadMore, viewChange) {
  return {
    startDateTime:
      loadMore && listPeriod.value
        ? moment(listPeriod.value.end, 'YYYY-MM-DD').add(1, 'days').format('YYYY-MM-DD')
        : null,
    endDateTime: loadMore ? null : searchEnd.value,
    monthsLoad: 0,
    // a switch from the Month view loads the four week blocks up to the selected date
    weeksLoad:
      viewChange && calendarEventDate.value
        ? useCalendarPeriodWeeks(calendarEventDate.value)
        : CALENDAR_PERIOD_WEEKS,
  }
}

function setListData(listLoad, slots, occupied, waitingListSlots, busyness, period) {
  let loadedWeeksEmpty =
    !Object.keys(slots).length &&
    (skipWaitingListSlots() || !Object.keys(waitingListSlots || {}).length)

  // More dates searches four weeks, a load again with the saved end date (Back, duration change)
  // searches the whole period, so count its full weeks
  let loadedWeeks = CALENDAR_PERIOD_WEEKS

  if (!listLoad.more && period) {
    let periodStart = moment(period.start, 'YYYY-MM-DD')

    let periodDays = moment(period.end, 'YYYY-MM-DD').diff(periodStart, 'days') + 1

    loadedWeeks = Math.max(CALENDAR_PERIOD_WEEKS, Math.floor(periodDays / 7))
  }

  let data = listLoad.more
    ? {
        slots: { ...listData.value.slots, ...slots },
        occupied: { ...listData.value.occupied, ...occupied },
        waitingListSlots: { ...listData.value.waitingListSlots, ...waitingListSlots },
        busyness: { ...listData.value.busyness, ...busyness },
      }
    : { slots, occupied, waitingListSlots: waitingListSlots || {}, busyness }

  listData.value = data

  listPeriod.value = period
    ? {
        start: listLoad.more && listPeriod.value ? listPeriod.value.start : period.start,
        end: period.end,
        last: period.last,
      }
    : null

  // saved with the selected date, so these weeks are loaded again when the customer comes back
  searchStart.value = listPeriod.value ? listPeriod.value.start : null

  searchEnd.value = listPeriod.value ? listPeriod.value.end : null

  calendarListState.value = {
    canLoadMore: !!listPeriod.value && !listPeriod.value.last,
    loadingMore: false,
    // weeks in the list, so the heading counts every More dates load
    weeks: (listLoad.more ? calendarListState.value.weeks : 0) + loadedWeeks,
    // weeks loaded in a row without free dates, so the message counts every More dates load
    emptyWeeks: loadedWeeksEmpty
      ? (listLoad.more ? calendarListState.value.emptyWeeks : 0) + loadedWeeks
      : 0,
  }

  return data
}

function getSlotsCallback(
  listLoad,
  keptSelection,
  slots,
  occupied,
  minimumDateTime,
  maximumDateTime,
  busyness,
  appCount,
  lastBookedProviderId,
  customCallback,
  waitingListSlots = {},
  requestedServiceId,
  requestedCartItemIndex,
  period = null,
) {
  if (listLoad) {
    // another view or a newer load has replaced this one
    if (listLoad.id !== listLoadId) {
      return
    }

    let data = setListData(listLoad, slots, occupied, waitingListSlots, busyness, period)

    slots = data.slots

    occupied = data.occupied

    waitingListSlots = data.waitingListSlots

    busyness = data.busyness
  }

  calendarMinimumDate.value = minimumDateTime
  calendarMaximumDate.value = maximumDateTime

  calendarEvents.value = useCalendarEvents(slots, waitingListSlots)

  calendarWaitingListSlots.value = waitingListSlots || {}

  let result = useSlotsCallback(
    store,
    slots,
    occupied,
    minimumDateTime,
    maximumDateTime,
    busyness,
    appCount,
    lastBookedProviderId,
    searchStart,
    searchEnd,
    requestedServiceId,
    requestedCartItemIndex,
    getSelectedDateWaitingListTimes(minimumDateTime),
  )

  if (props.serviceId) {
    let service = store.getters['entities/getService'](props.serviceId)

    let periodPricingResult =
      !props.isPackage &&
      service.customPricing.enabled === 'period' &&
      !licence.isLite &&
      !licence.isStarter &&
      !licence.isBasic
        ? useSlotsPricing(store, slots, service.id)
        : null

    periodPricing.value = periodPricingResult ? periodPricingResult : null
  }

  if ('calendarStartDate' in result) {
    calendarStartDate.value = selectedYearMonth.value
      ? selectedYearMonth.value + '-01'
      : result.calendarStartDate
  }

  // More dates only adds the next weeks, so the selected date and time stay as they are
  if (!listLoad || !listLoad.more) {
    keepsViewSelection.value = false

    if ('calendarEventSlot' in result) {
      calendarEventSlot.value = result.calendarEventSlot
    }

    if ('calendarEventSlots' in result) {
      calendarEventSlots.value = result.calendarEventSlots
    }

    if ('calendarEventDate' in result) {
      calendarEventDate.value = result.calendarEventDate
    }
  }

  // A switch to the other view keeps the selected date and time, also when the form selects
  // another one on every load (rescheduling selects the booked time)
  if (
    keptSelection &&
    keptSelection.date in slots &&
    (!keptSelection.time || keptSelection.time in slots[keptSelection.date]) &&
    (keptSelection.date !== calendarEventDate.value ||
      keptSelection.time !== calendarEventSlot.value)
  ) {
    keepsViewSelection.value = true

    calendarStartDate.value = keptSelection.date

    calendarEventDate.value = keptSelection.date

    calendarEventSlot.value = keptSelection.time

    calendarEventSlots.value = useDateAvailableSlots
      ? useDateAvailableSlots(store, keptSelection.date)
      : Object.keys(slots[keptSelection.date])
  }

  calendarEventBusySlots.value = calendarEventDate.value ? useBusySlots(store) : []

  // Refresh waiting list times for currently selected date (clear if none)
  calendarWaitingListTimes.value = getSelectedDateWaitingListTimes(minimumDateTime)

  if (store.getters['appointmentWaitingListOptions/getIsWaitingListSlot']) {
    refreshWaitingListSelection()
  }

  nextTick(() => {
    customCallback()

    calendarSlotsLoading.value = false

    emits('loadingSlots', false)
  })
}

function getSlots(customCallback, loadMore = false, viewChange = false) {
  if (loadMore) {
    calendarListState.value.loadingMore = true
  } else {
    calendarSlotsLoading.value = true
  }

  // the selection before a switch to the other view, kept by the reload
  const keptSelection = viewChange
    ? { date: calendarEventDate.value, time: calendarEventSlot.value }
    : null

  emits('loadingSlots', true)

  const slotsParams = Object.assign(
    {
      startDateTime: searchStart.value,
      endDateTime: searchEnd.value,
    },
    props.slotsParams,
    isListView.value ? listSlotsParams(loadMore, viewChange) : {},
  )

  const listLoad = isListView.value ? { id: ++listLoadId, more: loadMore } : null

  const cartItemIndex = store.getters['booking/getCartItemIndex']

  if (slotsParams.serviceId) {
    store.commit('booking/setBusyness', {
      serviceId: slotsParams.serviceId,
      busyness: {},
      cartItemIndex,
    })
  }

  useAppointmentSlots(
    slotsParams,
    props.fetchedSlots,
    (...response) => getSlotsCallback(listLoad, keptSelection, ...response),
    customCallback,
    store.getters['appointmentWaitingListOptions/getOptions'],
    // Resolve at response time from reactive sources so a service switch can
    // discard stale requests. Fall back to the request snapshot only for
    // packages, where booking.appointment.serviceId stays null.
    () => {
      const activeServiceId = props.serviceId || store.getters['booking/getServiceId']

      if (activeServiceId) {
        return activeServiceId
      }

      return props.isPackage ? slotsParams.serviceId : null
    },
    cartItemIndex,
  ).catch((error) => {
    // a failed More dates load must not keep the button disabled
    if (listLoad && listLoad.more && listLoad.id === listLoadId) {
      calendarListState.value.loadingMore = false

      emits('loadingSlots', false)
    }

    throw error
  })
}

function unsetData() {
  calendarEventSlots.value = []

  calendarEventSlot.value = ''
}

defineExpose({
  loadSlots,
  unsetData,
  calendarSlotsLoading,
})
</script>

<script>
export default {
  name: 'CalendarBlock',
}
</script>

<style lang="scss">
// am -- amelia
// fs -- form steps

.amelia-v2-booking #amelia-container {
  // Amelia Form Steps
  .am-fs {
    // Container Wrapper
    &__main {
      &-heading {
        &-inner {
          display: flex;
          align-items: center;

          .am-heading-prev {
            margin-right: 12px;
          }
        }
      }
      &-inner {
        &#{&}-dt {
          padding: 0 20px;
        }
      }
    }
  }

  // Skeleton
  .am-skeleton-slots {
    &-mobile {
      padding: 0px;

      .am-skeleton-slots-days {
        gap: 6px;

        .el-skeleton__item {
          height: 28px;
          max-width: 56px;
        }
      }
    }

    &-filters {
      display: flex;
      flex-direction: row;
      justify-content: space-between;
      padding: 0 0 24px;

      .el-skeleton__item {
        height: 36px;
        width: 20%;
      }

      :first-child {
        width: 26%;
        margin-right: 16px;
      }

      :last-child {
        width: 16%;
        margin-left: 16px;
      }
    }

    &-weekdays {
      padding-bottom: 12px;
      display: flex;
      flex-direction: row;
      justify-content: space-around;

      .el-skeleton__item {
        max-width: 30px;
        height: 24px;
      }
    }

    &-days {
      display: grid;
      grid-template-columns: 1fr 1fr 1fr 1fr 1fr 1fr 1fr;
      gap: 8px;

      .el-skeleton__item {
        margin: 0 1.5px;
        height: 40px;
        max-width: 56px;
      }
    }
  }
}
</style>
