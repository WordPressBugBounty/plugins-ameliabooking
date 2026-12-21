<template>
  <div class="am-cc" :style="cssVars">
    <AmCollapse>
      <AmCollapseItem heading-class="am-cc__heading-wrapper" :side="props.parentWidth > 500">
        <template #heading>
          <div class="am-cc__heading-info__part" :class="props.responsiveClass">
            <div class="am-cc__time">
              {{ props.start }}
            </div>

            <template v-if="props.parentWidth > 500">
              <AppointmentStatus
                v-if="
                  props.reservation &&
                  props.reservation.type === 'appointment' &&
                  shortcodeData.cabinetType === 'employee' &&
                  amSettings.roles.allowWriteAppointments
                "
                :id="props.reservation.id"
                :status="props.reservation.status"
                class="am-cc__status am-cc__status--dropdown"
                @status-change="(message, type) => emits('statusChange', message, type)"
              />
              <div
                v-else-if="props.booking"
                class="am-cc__status"
                :class="`am-cc__status-${status.class}`"
                :aria-label="status.label"
              >
                {{ status.label }}
              </div>
            </template>
          </div>

          <div class="am-cc__heading-info__part am-flex-wrap" :class="props.responsiveClass">
            <div class="am-cc__name">
              {{ props.name }}
            </div>

            <div
              v-if="props.reservation.type === 'event' && shortcodeData.cabinetType === 'employee'"
              class="am-cc__places"
            >
              {{ places }}
            </div>

            <div
              v-if="
                props.reservation.type === 'appointment' &&
                shortcodeData.cabinetType === 'employee' &&
                props.customers.length === 1 &&
                props.customizedOptions.customer.visibility
              "
              class="am-cc__customer"
            >
              <span
                v-if="props.customers[0].bookingStatus === 'waiting'"
                class="am-icon-clock am-cc__customer-waiting"
              ></span>
              {{ `${props.customers[0].firstName} ${props.customers[0].lastName}` }}
            </div>

            <div v-if="bookingPartyText" class="am-cc__customer">
              {{ bookingPartyText }}
            </div>
          </div>

          <div
            v-if="
              props.parentWidth <= 500 &&
              (((!licence.isStarter || menuVisible()) &&
                shortcodeData.cabinetType !== 'employee' &&
                bookingPositiveStatus() &&
                props.booking.status !== 'waiting' &&
                !props.isPackageBooking &&
                !props.booking.packageCustomerService &&
                props.booking.price > 0 &&
                usePaymentFromCustomerPanel(props.reservation, props.bookable.settings)) ||
                (props.reservation &&
                  props.reservation.type === 'appointment' &&
                  shortcodeData.cabinetType === 'employee' &&
                  amSettings.roles.allowWriteAppointments) ||
                props.booking)
            "
            class="am-cc__heading-info__part"
            :class="props.responsiveClass"
          >
            <PaymentButton
              v-if="
                (!licence.isStarter || menuVisible()) &&
                shortcodeData.cabinetType !== 'employee' &&
                bookingPositiveStatus() &&
                props.booking.status !== 'waiting' &&
                !props.isPackageBooking &&
                !props.booking.packageCustomerService &&
                props.booking.price > 0 &&
                usePaymentFromCustomerPanel(props.reservation, props.bookable.settings)
              "
              :btn-size="props.parentWidth > 500 ? 'micro' : 'small'"
              :reservation="props.reservation"
              :bookable="props.bookable"
            />

            <AppointmentStatus
              v-if="
                props.reservation &&
                props.reservation.type === 'appointment' &&
                shortcodeData.cabinetType === 'employee' &&
                amSettings.roles.allowWriteAppointments
              "
              :id="props.reservation.id"
              :status="props.reservation.status"
              class="am-cc__status am-cc__status--dropdown"
              @status-change="(message, type) => emits('statusChange', message, type)"
            />
            <div
              v-else-if="props.booking"
              class="am-cc__status"
              :class="`am-cc__status-${status.class}`"
              :aria-label="status.label"
            >
              {{ status.label }}
            </div>
          </div>

          <div
            v-if="shortcodeData.cabinetType === 'employee'"
            ref="actionsRef"
            class="am-cc__heading-actions"
            :class="props.responsiveClass"
          >
            <el-popover
              v-if="
                props.reservation.type === 'appointment'
                  ? amSettings.roles.allowWriteAppointments
                  : true
              "
              ref="editRef"
              :id="editPopperId"
              :visible="editPopVisible"
              :persistent="false"
              :show-arrow="false"
              :width="'auto'"
              :popper-class="'am-cc__popper'"
              :popper-style="cssVars"
              trigger="click"
            >
              <template #reference>
                <AmButton
                  v-if="props.reservation"
                  ref="menuTriggerRef"
                  class="am-cc__edit-btn"
                  category="secondary"
                  type="text"
                  size="micro"
                  icon="dots-vertical"
                  :icon-only="true"
                  :aria-label="amLabels.edit"
                  aria-haspopup="menu"
                  :aria-expanded="editPopVisible ? 'true' : 'false'"
                  @click="editItem"
                  @keydown="onMenuTriggerKeydown"
                ></AmButton>
              </template>
              <div
                v-if="
                  (props.reservation.type === 'appointment' &&
                    amSettings.roles.allowWriteAppointments) ||
                  props.reservation.type === 'event'
                "
                v-click-outside="closeEditItemPopup"
                class="am-cc__edit"
                role="menu"
                @keydown="onMenuKeydown"
              >
                <template
                  v-if="
                    (props.reservation.type === 'appointment' &&
                      amSettings.roles.allowWriteAppointments) ||
                    (props.reservation.type === 'event' && amSettings.roles.allowWriteEvents)
                  "
                >
                  <!-- Edit Appointment -->
                  <AmButton
                    class="am-cc__edit-item am-edit"
                    category="secondary"
                    type="text"
                    prefix="edit"
                    role="menuitem"
                    :aria-label="amLabels.edit"
                    @click="editReservation(props.reservation.type)"
                  >
                    <span class="am-cc__edit-text">
                      {{ amLabels.edit }}
                    </span>
                  </AmButton>
                  <!-- /Edit Appointment -->
                </template>

                <template v-if="props.reservation.type === 'event'">
                  <!-- Add Attendee -->
                  <AmButton
                    v-if="amSettings.roles.allowWriteEvents && amSettings.roles.allowWriteCustomers"
                    class="am-cc__edit-item am-edit"
                    category="secondary"
                    type="text"
                    prefix="users-plus"
                    role="menuitem"
                    :aria-label="amLabels.event_add_attendee"
                    @click="addEventAttendee(props.reservation)"
                  >
                    <span class="am-cc__edit-text">
                      {{ amLabels.event_add_attendee }}
                    </span>
                  </AmButton>
                  <!-- /Add Attendee -->

                  <!-- List Event Attendees -->
                  <AmButton
                    class="am-cc__edit-item am-edit"
                    category="secondary"
                    type="text"
                    prefix="user"
                    role="menuitem"
                    :aria-label="amLabels.attendees"
                    @click="listEventAttendees(props.reservation)"
                  >
                    <span class="am-cc__edit-text">
                      {{ amLabels.attendees }}
                    </span>
                  </AmButton>
                  <!-- /List Event Attendees -->
                </template>
              </div>
            </el-popover>
          </div>
          <div
            v-else-if="!licence.isStarter || menuVisible()"
            ref="actionsRef"
            class="am-cc__heading-actions"
            :class="props.responsiveClass"
          >
            <PaymentButton
              v-if="
                props.parentWidth > 500 &&
                bookingPositiveStatus() &&
                props.booking.status !== 'waiting' &&
                !props.isPackageBooking &&
                !props.booking.packageCustomerService &&
                props.booking.price > 0 &&
                usePaymentFromCustomerPanel(props.reservation, props.bookable.settings)
              "
              :reservation="props.reservation"
              :bookable="props.bookable"
            >
            </PaymentButton>
            <el-popover
              v-if="
                !licence.isStarter ||
                (bookingPositiveStatus() &&
                  (props.reservation.cancelable ||
                    (amSettings.roles.allowCustomerReschedule && props.reservation.reschedulable)))
              "
              ref="editRef"
              :id="editPopperId"
              :visible="editPopVisible"
              :persistent="false"
              :show-arrow="false"
              :width="'auto'"
              :popper-class="'am-cc__popper'"
              :popper-style="cssVars"
              trigger="click"
            >
              <template #reference>
                <AmButton
                  v-if="props.booking"
                  ref="menuTriggerRef"
                  class="am-cc__edit-btn"
                  category="secondary"
                  type="text"
                  size="micro"
                  icon="dots-vertical"
                  :icon-only="true"
                  :aria-label="amLabels.edit"
                  aria-haspopup="menu"
                  :aria-expanded="editPopVisible ? 'true' : 'false'"
                  @click="editItem"
                  @keydown="onMenuTriggerKeydown"
                ></AmButton>
              </template>
              <div
                v-click-outside="closeEditItemPopup"
                class="am-cc__edit"
                role="menu"
                @keydown="onMenuKeydown"
              >
                <!-- Reschedule -->
                <AmButton
                  v-if="
                    props.reservation.type === 'appointment' &&
                    bookingPositiveStatus() &&
                    amSettings.roles.allowCustomerReschedule &&
                    props.reservation.reschedulable
                  "
                  class="am-cc__edit-item"
                  category="secondary"
                  type="text"
                  prefix="date-time"
                  role="menuitem"
                  :aria-label="amLabels.reschedule"
                  @click="rescheduleItem"
                >
                  <span class="am-cc__edit-text">
                    {{ amLabels.reschedule }}
                  </span>
                </AmButton>
                <!-- /Reschedule -->

                <!-- Invoice -->
                <AmButton
                  v-if="
                    !licence.isStarter &&
                    props.booking.status !== 'waiting' &&
                    amSettings.featuresIntegrations.invoices.enabled &&
                    !paidByAnotherPerson
                  "
                  class="am-cc__edit-item"
                  category="secondary"
                  type="text"
                  prefix="eye"
                  role="menuitem"
                  :aria-label="amLabels['preview_invoice']"
                  @click="previewInvoice"
                >
                  <span class="am-cc__edit-text">
                    {{ amLabels['preview_invoice'] }}
                  </span>
                </AmButton>
                <AmButton
                  v-if="
                    !licence.isStarter &&
                    props.booking.status !== 'waiting' &&
                    amSettings.featuresIntegrations.invoices.enabled &&
                    !paidByAnotherPerson
                  "
                  class="am-cc__edit-item"
                  category="secondary"
                  type="text"
                  prefix="download"
                  role="menuitem"
                  :aria-label="amLabels['download_invoice']"
                  @click="downloadInvoice"
                >
                  <span class="am-cc__edit-text">
                    {{ amLabels['download_invoice'] }}
                  </span>
                </AmButton>
                <!-- /Invoice -->

                <!-- Cancel item -->
                <AmButton
                  v-if="props.reservation.cancelable && bookingPositiveStatus()"
                  class="am-cc__edit-item am-delete"
                  category="secondary"
                  type="text"
                  prefix="clearable"
                  role="menuitem"
                  :aria-label="amLabels.cancel"
                  @click="cancelItem"
                >
                  <span class="am-cc__edit-text">
                    {{ amLabels.cancel }}
                  </span>
                </AmButton>
                <!-- /Cancel item -->
              </div>
            </el-popover>
          </div>
        </template>

        <template #default>
          <div class="am-cc__content" :class="props.responsiveClass">
            <div class="am-cc__content-inner">
              <!-- Employee -->
              <template v-if="originKey === 'capc' && customizedOptions.employee.visibility">
                <CollapseCardPopover
                  v-if="
                    Array.isArray(props.employee)
                      ? props.employee.length
                      : Object.keys(props.employee).length
                  "
                  :header-text="
                    Array.isArray(props.employee)
                      ? amLabels.view_employees
                      : amLabels.provider_profile
                  "
                  type="employee"
                  :content-data="props.employee"
                >
                  <template #default>
                    <div class="am-cc__data" tabindex="0">
                      <span class="am-icon-user"></span>
                      <span class="am-cc__data-text">
                        {{ employeesString(props.employee) }}
                      </span>
                    </div>
                  </template>
                </CollapseCardPopover>
              </template>
              <!-- /Employee -->

              <!-- Customers -->
              <template
                v-if="
                  originKey === 'cape' &&
                  props.reservation.type === 'appointment' &&
                  props.customizedOptions.customer.visibility
                "
              >
                <CollapseCardPopover
                  v-if="props.customers.length"
                  :header-text="props.customers.length > 1 ? amLabels.customers : amLabels.customer"
                  type="customers"
                  :content-data="props.customers"
                >
                  <template #default>
                    <div class="am-cc__data" tabindex="0">
                      <span class="am-icon-user"></span>
                      <span class="am-cc__data-text">
                        {{ props.customers.length > 1 ? amLabels.customers : amLabels.customer }}
                      </span>
                    </div>
                  </template>
                </CollapseCardPopover>
              </template>
              <!-- /Customers -->

              <!-- Price -->
              <div
                v-if="props.price && props.customizedOptions.price.visibility"
                class="am-cc__data"
              >
                <span class="am-icon-payments"></span>
                <span class="am-cc__data-text">{{ useFormattedPrice(props.price) }}</span>
              </div>
              <!-- /Price -->

              <!-- Slot -->
              <div v-if="props.duration" class="am-cc__data">
                <span class="am-icon-clock"></span>
                <span class="am-cc__data-text">{{
                  useSecondsToDuration(props.duration, amLabels.h, amLabels.min)
                }}</span>
              </div>
              <!-- /Slot -->

              <!-- Periods -->
              <CollapseCardPopover
                v-if="periods.length"
                :header-text="amLabels.event_timetable"
                type="period"
                :content-data="props.periods"
              >
                <template #default>
                  <div class="am-cc__data" tabindex="0">
                    <span class="am-icon-clock"></span>
                    <span class="am-cc__data-text">
                      {{ amLabels.event_timetable }}
                    </span>
                  </div>
                </template>
              </CollapseCardPopover>
              <!-- /Periods -->

              <!-- GoogleMeet Link -->
              <div
                v-if="
                  amSettings.featuresIntegrations.googleCalendar.enabled && props.googleMeetLink
                "
                class="am-cc__data link"
              >
                <span class="am-icon-link"></span>
                <a
                  class="am-cc__data-text link"
                  :href="props.googleMeetLink"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {{ amLabels.google_meet_link }}
                </a>
              </div>
              <!-- /GoogleMeet link -->

              <!-- Microsoft Teams Link -->
              <div
                v-if="
                  amSettings.featuresIntegrations.outlookCalendar.enabled &&
                  props.microsoftTeamsLink
                "
                class="am-cc__data link"
              >
                <span class="am-icon-link"></span>
                <a
                  class="am-cc__data-text link"
                  :href="props.microsoftTeamsLink"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {{ amLabels.microsoft_teams_link }}
                </a>
              </div>
              <!-- /Microsoft Teams link -->

              <!-- Zoom Link -->
              <div
                v-if="amSettings.featuresIntegrations.zoom.enabled && props.zoomLink"
                class="am-cc__data link"
              >
                <span class="am-icon-link"></span>
                <a
                  class="am-cc__data-text link"
                  :href="props.zoomLink"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {{ amLabels.zoom_link }}
                </a>
              </div>
              <!-- /Zoom link -->

              <!-- Lesson Space Link -->
              <div
                v-if="amSettings.featuresIntegrations.lessonSpace.enabled && props.lessonSpaceLink"
                class="am-cc__data link"
              >
                <span class="am-icon-link"></span>
                <a
                  class="am-cc__data-text link"
                  :href="props.lessonSpaceLink"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {{ amLabels.lesson_space_link }}
                </a>
              </div>
              <!-- /Lesson Space Link -->

              <!-- Extras -->
              <CollapseCardPopover
                v-if="Object.keys(props.extras).length"
                :header-text="`${Object.keys(props.extras).length} ${amLabels.extras}`"
                type="extras"
                :content-data="props.extras"
              >
                <template #default>
                  <div class="am-cc__data" tabindex="0">
                    <span class="am-icon-border-plus"></span>
                    <span class="am-cc__data-text">
                      {{ `${Object.keys(props.extras).length} ${amLabels.extras}` }}
                    </span>
                  </div>
                </template>
              </CollapseCardPopover>
              <!-- /Extras -->

              <!-- Custom Fields -->
              <CollapseCardDialog
                v-if="
                  props.customFields.length && amSettings.featuresIntegrations.customFields.enabled
                "
                append-dialog-to=".am-fs__main-inner"
                component-name="customField"
                :content-data="props.customFields"
                :customized-options="props.customizedOptions"
              >
                <template #trigger>
                  <div class="am-cc__data link">
                    <span class="am-icon-file-text"></span>
                    <span class="am-cc__data-text">
                      {{ amLabels.custom_fields }}
                    </span>
                  </div>
                </template>
              </CollapseCardDialog>
              <!-- /Custom Fields -->

              <!-- Tickets -->
              <CollapseCardPopover
                v-if="Object.keys(props.tickets).length"
                :header-text="amLabels.event_tickets"
                type="ticket"
                :content-data="props.tickets"
              >
                <template #default>
                  <div class="am-cc__data" tabindex="0">
                    <span class="am-icon-tickets"></span>
                    <span class="am-cc__data-text">
                      {{ amLabels.event_tickets }}
                    </span>
                  </div>
                </template>
              </CollapseCardPopover>
              <!-- /Tickets -->

              <!-- Location -->
              <div
                v-if="props.location"
                class="am-cc__data"
                :class="{ link: props.location.address }"
              >
                <span class="am-icon-locations"></span>
                <a
                  v-if="props.location.address"
                  class="am-cc__data-text"
                  :href="`https://maps.google.com/?q=${props.location.address}`"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  {{ props.location.name }}
                </a>
                <span v-else class="am-cc__data-text">
                  {{ props.location.name }}
                </span>
              </div>
              <!-- /Location -->

              <!-- QR Code -->
              <CollapseCardPopover
                v-if="props.qrCodes.length"
                type="qrCode"
                :header-text="amLabels.e_tickets"
                :content-data="props.qrCodes"
              >
                <template #default>
                  <div class="am-cc__data" tabindex="0">
                    <span class="am-icon-tickets"></span>
                    <span class="am-cc__data-text">
                      {{ amLabels.e_tickets }}
                    </span>
                  </div>
                </template>
              </CollapseCardPopover>
              <!-- /QR Code -->
            </div>
          </div>
        </template>
      </AmCollapseItem>
    </AmCollapse>
  </div>
</template>

<script setup>
// * Import from Vue
import { ref, computed, inject, nextTick, getCurrentInstance } from 'vue'

// * Import from Libraries
import { ClickOutside as vClickOutside } from 'element-plus'

// * Components
import AmCollapse from '../../../../../_components/collapse/AmCollapse.vue'
import AmCollapseItem from '../../../../../_components/collapse/AmCollapseItem.vue'
import CollapseCardPopover from './popover/CollapseCardPopover.vue'
import PaymentButton from '../PaymentButton.vue'
import AppointmentStatus from '../../Appointments/AppointmentStatus.vue'

// * Composables
import { useColorTransparency } from '../../../../../../assets/js/common/colorManipulation'
import { useFormattedPrice } from '../../../../../../assets/js/common/formatting'
import { useSecondsToDuration } from '../../../../../../assets/js/common/date'
import { usePaymentFromCustomerPanel } from '../../../../../../assets/js/public/cabinet'
import {
  useBookedByText,
  useBookedForText,
} from '../../../../../../assets/js/public/bookingForAnotherPerson'
import httpClient from '../../../../../../plugins/axios'
import { useStore } from 'vuex'
import { createFileUrlFromResponse } from '../../../../../../assets/js/common/helper'
import AmButton from '@/views/_components/button/AmButton.vue'
import { useElementSize } from '@vueuse/core'
import CollapseCardDialog from './dialog/CollapseCardDialog.vue'

// * Vars
let store = useStore()

// * Component porps
let props = defineProps({
  id: {
    type: Number,
    default: 0,
  },
  start: {
    type: [String, Object, Array, Function],
    required: true,
  },
  name: {
    type: String,
    default: '',
  },
  employee: {
    type: [Object, Array],
    default: () => {},
  },
  customers: {
    type: [Array],
    default: () => {},
  },
  location: {
    type: [String, Object],
    default: '',
  },
  qrCodes: {
    type: Array,
    default: () => [],
  },
  price: {
    type: Number,
    default: 0,
  },
  duration: {
    type: Number,
    default: 0,
  },
  periods: {
    type: Array,
    default: () => {},
  },
  extras: {
    type: Object,
    default: () => {},
  },
  tickets: {
    type: Object,
    default: () => {},
  },
  customFields: {
    type: Array,
    default: () => [],
  },
  googleMeetLink: {
    type: String,
    default: '',
  },
  microsoftTeamsLink: {
    type: String,
    default: '',
  },
  zoomLink: {
    type: String,
    default: '',
  },
  lessonSpaceLink: {
    type: String,
    default: '',
  },
  reservation: {
    type: Object,
    default: () => {},
  },
  bookable: {
    type: Object,
    default: () => {},
  },
  booking: {
    type: Object,
    default: () => {},
  },
  isPackageBooking: {
    type: Boolean,
    default: false,
  },
  responsiveClass: {
    type: String,
    default: '',
  },
  parentWidth: {
    type: Number,
    default: 1200,
  },
  customizedOptions: {
    type: Object,
    required: true,
  },
})

// * Component emits
let emits = defineEmits([
  'cancelBooking',
  'rescheduling',
  'editAppointment',
  'editEvent',
  'addEventAttendee',
  'listEventAttendees',
  'statusChange',
  'showQrCodes',
  'openCollapseCardDialog',
])

// * Data in shortcode
const shortcodeData = inject('shortcodeData')

// * Root Settings
const amSettings = inject('settings')

let originKey = inject('originKey')

// * Labels
const amLabels = inject('amLabels')

// * Plugin Licence
let licence = inject('licence')

// * Actions Ref
let actionsRef = ref(null)
let { width: actionsWidth } = useElementSize(actionsRef)

let editPopVisible = ref(false)
let editRef = ref(null)
let menuTriggerRef = ref(null)
const editPopperId = `am-cc-edit-popover-${getCurrentInstance().uid}`

function editItem(e) {
  e.stopPropagation()
  editPopVisible.value = !editPopVisible.value
}

function onMenuTriggerKeydown(e) {
  const openKeys = ['Enter', ' ', 'Spacebar', 'ArrowDown']

  if (openKeys.includes(e.key)) {
    e.preventDefault()
    e.stopPropagation()
    editPopVisible.value = true
    focusFirstMenuItem()
  }

  if (e.key === 'Escape') {
    e.preventDefault()
    e.stopPropagation()
    closeEditItemPopup(true)
  }
}

function getEditPopperRoot(container = null) {
  const fromContainer = container?.closest?.('.am-cc__popper')

  if (fromContainer) {
    return fromContainer
  }

  if (!editRef.value || !editPopVisible.value) {
    return null
  }

  const popperById = document.getElementById(editPopperId)

  if (popperById) {
    return popperById
  }

  const trigger = menuTriggerRef.value?.$el || menuTriggerRef.value
  const describedBy = trigger?.getAttribute?.('aria-describedby')

  return describedBy ? document.getElementById(describedBy) : null
}

function getVisibleMenuItems(container = null) {
  const popperRoot = getEditPopperRoot(container)

  if (!popperRoot) {
    return []
  }

  return Array.from(popperRoot.querySelectorAll('.am-cc__edit-item')).filter(
    (item) => !item.disabled && item.offsetParent !== null,
  )
}

function focusFirstMenuItem() {
  nextTick(() => {
    const firstItem = getVisibleMenuItems()[0]

    if (firstItem) {
      firstItem.focus()
    }
  })
}

function focusMenuTrigger() {
  nextTick(() => {
    const trigger = menuTriggerRef.value?.$el || menuTriggerRef.value

    if (trigger && typeof trigger.focus === 'function') {
      trigger.focus()
    }
  })
}

function onMenuKeydown(e) {
  const menuItems = getVisibleMenuItems(e.currentTarget)

  if (!menuItems.length) {
    return
  }

  const currentIndex = menuItems.indexOf(document.activeElement)

  if (e.key === 'Escape') {
    e.preventDefault()
    e.stopPropagation()
    closeEditItemPopup(true)
    return
  }

  if (e.key === 'Tab') {
    closeEditItemPopup()
    return
  }

  if (e.key === 'Home') {
    e.preventDefault()
    menuItems[0].focus()
    return
  }

  if (e.key === 'End') {
    e.preventDefault()
    menuItems[menuItems.length - 1].focus()
    return
  }

  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()

    const step = e.key === 'ArrowDown' ? 1 : -1
    const fallbackIndex = e.key === 'ArrowDown' ? 0 : menuItems.length - 1
    const nextIndex =
      currentIndex === -1
        ? fallbackIndex
        : (currentIndex + step + menuItems.length) % menuItems.length

    menuItems[nextIndex].focus()
  }
}

function menuVisible() {
  return (
    bookingPositiveStatus() &&
    ((!props.isPackageBooking &&
      props.booking.price > 0 &&
      usePaymentFromCustomerPanel(props.reservation, props.bookable.settings)) ||
      !!(
        props.reservation.cancelable ||
        (amSettings.roles.allowCustomerReschedule && props.reservation.reschedulable)
      ))
  )
}

function bookingPositiveStatus() {
  return (
    (props.booking && props.booking.status === 'approved') ||
    props.booking.status === 'pending' ||
    props.booking.status === 'waiting'
  )
}

function previewInvoice() {
  if (props.reservation.type === 'appointment') store.commit('cabinet/setAppointmentsLoading', true)
  if (props.reservation.type === 'event') store.commit('cabinet/setEventsLoading', true)

  httpClient
    .post(
      '/invoices/' + props.reservation.bookings[0].payments[0].id,
      { format: 'pdf' },
      { params: { source: 'cabinet-customer' } },
    )
    .then((response) => {
      window.open(createFileUrlFromResponse(response))
    })
    .catch((e) => {
      console.log(e.message)
    })
    .finally(() => {
      if (props.reservation.type === 'appointment')
        store.commit('cabinet/setAppointmentsLoading', false)
      if (props.reservation.type === 'event') store.commit('cabinet/setEventsLoading', false)
    })
}

function downloadInvoice() {
  if (props.reservation.type === 'appointment') store.commit('cabinet/setAppointmentsLoading', true)
  if (props.reservation.type === 'event') store.commit('cabinet/setEventsLoading', true)

  const format = amSettings.notifications.invoiceFormat || 'pdf'
  httpClient
    .post(
      '/invoices/' + props.reservation.bookings[0].payments[0].id,
      { format: format },
      { params: { source: 'cabinet-customer' } },
    )
    .then((response) => {
      let url = createFileUrlFromResponse(response, format)
      const a = document.createElement('a')
      a.href = url
      a.download = `Invoice.${format}`
      document.body.appendChild(a)
      a.click()
      document.body.removeChild(a)
    })
    .catch((e) => {
      console.log(e.message)
    })
    .finally(() => {
      if (props.reservation.type === 'appointment')
        store.commit('cabinet/setAppointmentsLoading', false)
      if (props.reservation.type === 'event') store.commit('cabinet/setEventsLoading', false)
    })
}

function closeEditItemPopup(focusTrigger = false) {
  editPopVisible.value = false

  if (focusTrigger) {
    focusMenuTrigger()
  }
}

function cancelItem() {
  emits('cancelBooking', props.booking)

  editPopVisible.value = false
}

function editReservation(type) {
  emits('edit' + type.charAt(0).toUpperCase() + type.slice(1), props.reservation)

  editPopVisible.value = false
}

function addEventAttendee(event) {
  emits('addEventAttendee', event)

  editPopVisible.value = false
}

function listEventAttendees(event) {
  emits('listEventAttendees', event)

  editPopVisible.value = false
}

function rescheduleItem() {
  emits('rescheduling', props.reservation, props.booking)

  editPopVisible.value = false
}

function employeesString(emp) {
  if (Array.isArray(emp)) {
    return amLabels.value.event_staff
  }

  if (!Array.isArray(emp) && emp.rank && emp.rank === 'organizer') {
    return amLabels.value.event_organizer
  }

  return `${props.employee.firstName} ${props.employee.lastName}`
}

function bookingCustomer(booking) {
  if (booking.customer) {
    return booking.customer
  }

  try {
    return booking.info ? JSON.parse(booking.info) : null
  } catch (e) {
    return null
  }
}

let profileId = computed(() => Number(store.getters['auth/getProfile']?.id))

let paidByAnotherPerson = computed(
  () => !!props.booking?.bookedById && Number(props.booking.bookedById) !== profileId.value,
)

let bookingPartyText = computed(() => {
  if (
    shortcodeData.value.cabinetType !== 'customer' ||
    !props.booking ||
    !props.booking.bookedById
  ) {
    return ''
  }

  if (!paidByAnotherPerson.value) {
    return Number(props.booking.customerId) !== profileId.value
      ? useBookedForText(amLabels.value, bookingCustomer(props.booking))
      : ''
  }

  return useBookedByText(amLabels.value, props.booking.bookedBy)
})

let places = computed(() => {
  if (props.reservation.type === 'event') {
    return (
      props.reservation.maxCapacity - props.reservation.places + '/' + props.reservation.maxCapacity
    )
  }

  return ''
})

let status = computed(() => {
  if (props.reservation.type === 'appointment') {
    return {
      label:
        amLabels.value[
          shortcodeData.value.cabinetType === 'employee'
            ? props.reservation.status
            : props.booking.status === 'approved'
              ? props.reservation.status
              : props.booking.status
        ],
      class:
        shortcodeData.value.cabinetType === 'employee'
          ? props.reservation.status
          : props.booking.status === 'approved'
            ? props.reservation.status
            : props.booking.status,
    }
  } else if (props.reservation.type === 'event') {
    if (shortcodeData.value.cabinetType === 'customer') {
      if (props.reservation.status === 'rejected' || props.reservation.status === 'canceled') {
        return {
          label: amLabels.value.canceled,
          class: 'canceled',
        }
      }

      return {
        label: amLabels.value[props.booking.status],
        class: props.booking.status,
      }
    }

    switch (props.reservation.status) {
      case 'rejected':
      case 'canceled':
        return {
          label: amLabels.value.canceled,
          class: 'canceled',
        }
      case 'full':
        return {
          label: amLabels.value.full,
          class: 'full',
        }
      case 'waiting':
        return {
          label: amLabels.value.waiting_list,
          class: 'waiting',
        }
      case 'upcoming':
        return {
          label: amLabels.value.upcoming,
          class: 'upcoming',
        }
      case 'approved':
        if (props.reservation.closed) {
          return {
            label: amLabels.value.closed,
            class: 'closed',
          }
        }

        if (props.reservation.opened && props.reservation.places > 0) {
          return {
            label: amLabels.value.opened,
            class: 'opened',
          }
        }
    }
  }

  return {
    label: '',
    class: '',
  }
})

let dropdownStatusWidth = computed(() => {
  if (
    props.reservation &&
    props.reservation.type === 'appointment' &&
    shortcodeData.value.cabinetType === 'employee' &&
    amSettings.roles.allowWriteAppointments
  ) {
    if (props.parentWidth <= 440) return '70px'
    if (props.parentWidth <= 690) return '150px'
    return '160px'
  }

  return 'auto'
})

/*************
 * Customize *
 *************/
// * Fonts
let amFonts = inject('amFonts')

// * Colors block
let amColors = inject('amColors')

let cssVars = computed(() => {
  return {
    '--am-c-cc-primary': amColors.value.colorPrimary,
    '--am-c-cc-primary-op15': useColorTransparency(amColors.value.colorPrimary, 0.15),
    '--am-c-cc-primary-op70': useColorTransparency(amColors.value.colorPrimary, 0.7),
    '--am-c-cc-error': amColors.value.colorError,
    '--am-c-cc-error-op15': useColorTransparency(amColors.value.colorError, 0.15),
    '--am-c-cc-warning': amColors.value.colorWarning,
    '--am-c-cc-warning-op15': useColorTransparency(amColors.value.colorWarning, 0.15),
    '--am-c-cc-success': amColors.value.colorSuccess,
    '--am-c-cc-success-op15': useColorTransparency(amColors.value.colorSuccess, 0.15),
    '--am-c-cc-bgr': amColors.value.colorMainBgr,
    '--am-c-cc-text': amColors.value.colorMainText,
    '--am-c-cc-text-op03': useColorTransparency(amColors.value.colorMainText, 0.03),
    '--am-c-cc-text-op10': useColorTransparency(amColors.value.colorMainText, 0.1),
    '--am-c-cc-text-op15': useColorTransparency(amColors.value.colorMainText, 0.15),
    '--am-c-cc-text-op70': useColorTransparency(amColors.value.colorMainText, 0.7),
    '--am-c-cc-text-op90': useColorTransparency(amColors.value.colorMainText, 0.9),
    '--am-font-family': amFonts.value.fontFamily,
    '--am-status-width': dropdownStatusWidth.value,
    '--am-actions-width': actionsWidth.value + 'px',

    // css properties
    '--am-rad-inp': '6px',
    '--am-fs-inp': '15px',
  }
})
</script>

<script>
export default {
  name: 'CollapseCard',
}
</script>

<style lang="scss">
@mixin collapse-card {
  // cc - collapse card
  .am-cc {
    * {
      font-family: var(--am-font-family), sans-serif;
      box-sizing: border-box;
    }

    &__heading {
      &-wrapper {
        padding: 12px 16px;
        flex-wrap: wrap;
        gap: 8px 0;

        .am-collapse-item__trigger-side {
          padding: 5px 6px;
          order: 2;
        }
      }

      &-info {
        &__part {
          display: flex;
          align-items: center;
          gap: 8px;
          width: 100%;
          justify-content: space-between;
          min-height: 32px;

          &:nth-child(1) {
            order: 0;
            width: calc(100% - var(--am-actions-width) - 44px);

            &.am-rw-500 {
              width: calc(100% - 44px);
            }
          }

          &:nth-child(2) {
            order: 3;

            &.am-rw-500 {
              order: 2;
            }
          }

          &:nth-child(3) {
            &.am-rw-500 {
              order: 3;

              .am-cc__status {
                margin-left: auto;
              }
            }
          }

          &.am-flex-wrap {
            flex-wrap: wrap;
          }

          &.am-rw-420 {
            flex-wrap: wrap;
          }
        }
      }

      &-actions {
        display: flex;
        align-items: center;
        justify-content: space-between;
        align-self: flex-start;
        order: 2;

        &.am-rw-500 {
          order: 1;

          .am-cc__edit-btn {
            margin-left: auto;
          }
        }

        .am-button {
          --am-padd-btn: 4px 6px 4px 12px;
        }

        .am-button-single {
          --am-padd-btn: 4px 12px 4px 12px;
        }
      }
    }

    &__time {
      display: flex;
      flex: 0 0 auto;
      align-items: center;
      justify-content: center;
      font-size: 14px;
      font-weight: 400;
      line-height: 1.428571429;
      color: var(--am-c-cc-text);
      background-color: var(--am-c-cc-text-op10);
      border-radius: 12px;
      padding: 2px 12px;
    }

    &__name {
      display: flex;
      font-size: 15px;
      font-weight: 500;
      line-height: 1.6;
      color: var(--am-c-cc-text);
    }

    &__employee {
      display: flex;
      font-size: 15px;
      font-weight: 400;
      line-height: 1.6;
      color: var(--am-c-cc-text);
    }

    &__places {
      display: flex;
      font-size: 14px;
      font-weight: 400;
      line-height: 1.428571429;
      color: var(--am-c-cc-text);

      &.am-rw- {
        &320 {
          order: 1;
          width: 100%;
        }
      }
    }

    &__customer {
      display: flex;
      align-items: center;
      font-size: 15px;
      font-weight: 400;
      line-height: 1.6;
      color: var(--am-c-cc-text);

      &.am-rw- {
        &320 {
          order: 1;
          width: 100%;
        }
      }

      &-waiting {
        margin-right: 6px;
        color: var(--am-c-cc-warning, #ffa500);
        font-size: 12px;
      }
    }

    &__status {
      display: flex;
      flex: 0 0 auto;
      align-items: center;
      justify-content: center;
      font-size: 14px;
      font-weight: 400;
      line-height: 1.428571429;
      border-radius: 12px;
      padding: 2px 12px;

      &--dropdown {
        width: var(--am-status-width);
        padding: 0;
        border-radius: unset;

        &:before {
          display: none;
        }
      }

      &:before {
        content: '';
        width: 8px;
        height: 8px;
        border-radius: 50%;
        margin: 0 4px 0 0;
      }

      &-canceled,
      &-no-show {
        color: var(--am-c-cc-error);
        background-color: var(--am-c-cc-error-op15);

        &:before {
          background-color: var(--am-c-cc-error);
        }
      }

      &-rejected {
        color: var(--am-c-cc-text);
        background-color: var(--am-c-cc-text-op15);

        &:before {
          background-color: var(--am-c-cc-text);
        }
      }

      &-closed {
        color: var(--am-c-cc-text);
        background-color: var(--am-c-cc-text-op15);

        &:before {
          background-color: var(--am-c-cc-text);
        }
      }

      &-pending,
      &-waiting,
      &-upcoming {
        color: var(--am-c-cc-warning);
        background-color: var(--am-c-cc-warning-op15);

        &:before {
          background-color: var(--am-c-cc-warning);
        }
      }

      &-approved,
      &-opened {
        color: var(--am-c-cc-success);
        background-color: var(--am-c-cc-success-op15);

        &:before {
          background-color: var(--am-c-cc-success);
        }
      }

      &-full {
        color: var(--am-c-cc-primary);
        background-color: var(--am-c-cc-primary-op15);

        &:before {
          background-color: var(--am-c-cc-primary);
        }
      }
    }

    &__edit {
      &-btn {
        margin: 0;
        padding: 0;
        line-height: 1;
        font-size: 24px;
        color: var(--am-c-cc-text);

        &:hover {
          background-color: transparent;
        }
      }

      &-item {
        display: flex;
        align-items: center;
        color: var(--am-c-cc-text);

        span[class^='am-icon'] {
          font-size: 24px;
        }
      }
    }

    &__content {
      display: flex;
      width: 100%;
      align-items: center;
      justify-content: center;
      padding: 0 16px 16px;

      &.am-rw-500 {
        padding: 16px 16px 0;
      }

      &-inner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0 8px;
        flex-wrap: wrap;
        width: 100%;
        border-radius: 8px;
        background-color: var(--am-c-cc-text-op03);
        padding: 12px;
      }
    }

    &__data {
      display: flex;
      align-items: center;
      color: var(--am-c-cc-text);

      &.el-tooltip__trigger,
      &.link {
        color: var(--am-c-cc-primary);
        cursor: pointer;

        &:hover {
          color: var(--am-c-cc-primary-op70);
        }

        &:focus-visible {
          outline: 2px solid var(--am-c-cc-primary);
          outline-offset: 2px;
          border-radius: 4px;
        }
      }

      &-text {
        font-size: 14px;
        font-weight: 400;
        line-height: 2;
        color: inherit;

        &:focus-visible {
          outline: 2px solid var(--am-c-cc-primary);
          outline-offset: 2px;
          border-radius: 4px;
        }

        &.link {
          text-decoration: none;
        }
      }

      [class^='am-icon'] {
        font-size: 28px;
        color: inherit;
        line-height: 1;
      }
    }

    .am-collapse-item {
      &__content {
        border-top: 0;
      }
    }
  }
}

@mixin collapse-card-popper {
  // cc - collapse card
  .am-cc {
    &__edit {
      display: flex;
      flex-direction: column;
      align-items: flex-start;

      &-item {
        background: transparent;
        color: var(--am-c-cc-text);
        padding: 4px;
        justify-content: flex-start;

        &:hover {
          background-color: var(--am-c-cc-text-op15);
        }

        &.am-delete {
          --am-c-cc-text: var(--am-c-cc-error);

          &:hover {
            background-color: var(--am-c-cc-error-op15);
          }
        }

        span[class^='am-icon'] {
          font-size: 24px;
          color: inherit;
          margin: 0 4px 0 0;
        }

        &.am-button {
          width: 100%;
          border: none;
        }
      }

      &-text {
        font-size: 14px;
        line-height: 1.7142857;
        color: inherit;
      }
    }
  }

  &.am-cc__popper {
    padding: 6px 4px;
    background-color: var(--am-c-cc-bgr);
    border-color: var(--am-c-cc-bgr);
    box-shadow: 0 2px 12px 0 var(--am-c-cc-text-op10);

    * {
      font-family: var(--am-font-family), sans-serif;
      box-sizing: border-box;
    }
  }
}

.amelia-v2-booking #amelia-container {
  @include collapse-card;
}

.el-popper.el-popover {
  @include collapse-card-popper;
}
</style>
