<template>
  <div
    ref="bfapRef"
    class="am-bfap"
    :class="[
      { 'am-bfap--active': enabled },
      { 'am-bfap--narrow': bfapWidth < 480 },
      { 'am-rtl': isRtl },
    ]"
  >
    <div class="am-bfap__toggle">
      <AmSwitch :id="switchId" v-model="enabled" :validate-event="false" />
      <label class="am-bfap__toggle-text" :for="switchId">
        <span class="am-bfap__toggle-title">
          {{ props.labels.booking_for_another_person }}
        </span>
        <span
          v-if="props.labels.booking_for_another_person_description"
          class="am-bfap__toggle-description"
        >
          {{ props.labels.booking_for_another_person_description }}
        </span>
      </label>
    </div>

    <div v-if="enabled" class="am-bfap__fields">
      <AmInputFormField
        v-model="attendeeFirstName"
        class="am-bfap__item"
        item-name="attendeeFirstName"
        :label="props.labels.attendee_first_name_colon"
        :placeholder="props.labels.enter_first_name"
      />

      <AmInputFormField
        v-model="attendeeLastName"
        class="am-bfap__item"
        item-name="attendeeLastName"
        :label="props.labels.attendee_last_name_colon"
        :placeholder="props.labels.enter_last_name"
      />

      <AmInputFormField
        v-if="props.emailVisible"
        v-model="attendeeEmail"
        class="am-bfap__item"
        item-name="attendeeEmail"
        item-type="email"
        :label="props.labels.attendee_email_colon"
        :placeholder="props.labels.enter_email"
      />

      <AmPhoneFormField
        v-if="props.phoneVisible"
        v-model="attendeePhone"
        v-model:country-code="attendeeCountryCode"
        class="am-bfap__item"
        item-name="attendeePhone"
        :label="props.labels.attendee_phone_colon"
        :placeholder="props.labels.enter_phone"
        :phone-error="props.phoneError"
        :no-results-label="props.labels.no_results_found"
        :is-whats-app="settings.notifications.whatsAppEnabled && !props.phoneError"
        :whats-app-label="props.labels.whatsapp_opt_in_text"
        @handle-phone-data="handlePhoneData"
      />
    </div>
  </div>
</template>

<script setup>
import AmSwitch from '../../_components/switch/AmSwitch.vue'
import AmInputFormField from '../../common/FormFields/AmInputFormField.vue'
import AmPhoneFormField from '../../common/FormFields/AmPhoneFormField.vue'

import { computed, ref } from 'vue'
import { useStore } from 'vuex'
import { useElementSize } from '@vueuse/core'
import { settings } from '../../../plugins/settings'
import { useAttendeeFormData } from '../../../assets/js/public/bookingForAnotherPerson'
import { getInternationalPhoneValue } from '../../../assets/js/common/phone'

let props = defineProps({
  storeModule: {
    type: String,
    required: true,
  },
  labels: {
    type: Object,
    required: true,
  },
  emailVisible: {
    type: Boolean,
    default: true,
  },
  phoneVisible: {
    type: Boolean,
    default: true,
  },
  phoneError: {
    type: Boolean,
    default: false,
  },
})

let store = useStore()

let isRtl = computed(() => store.getters['getIsRtl'])

let bfapRef = ref(null)
let { width: bfapWidth } = useElementSize(bfapRef)

let switchId = `am-bfap-switch-${Math.random().toString(36).slice(2, 8)}`

let enabled = computed({
  get: () => store.getters[`${props.storeModule}/getBookingForAnotherPerson`],
  set: (val) => {
    store.commit(`${props.storeModule}/setBookingForAnotherPerson`, !!val)
  },
})

let { attendeeFirstName, attendeeLastName, attendeeEmail, attendeePhone } = useAttendeeFormData(
  store,
  props.storeModule,
)

let attendeeCountryCode = computed({
  get: () => {
    const iso = store.getters[`${props.storeModule}/getAttendee`].countryPhoneIso
    return iso ? iso.toUpperCase() : ''
  },
  set: (val) => {
    store.commit(`${props.storeModule}/setAttendee`, {
      countryPhoneIso: val ? val.toLowerCase() : '',
    })
  },
})

function handlePhoneData(phoneData) {
  if (
    phoneData &&
    !phoneData.countryCode &&
    !store.getters[`${props.storeModule}/getAttendee`].countryPhoneIso &&
    settings.general.phoneDefaultCountryCode !== 'auto'
  ) {
    store.commit(`${props.storeModule}/setAttendee`, {
      countryPhoneIso: settings.general.phoneDefaultCountryCode.toLowerCase(),
    })
  }

  const countryCode = (
    phoneData?.countryCode ||
    store.getters[`${props.storeModule}/getAttendee`].countryPhoneIso ||
    ''
  ).toUpperCase()

  store.commit(`${props.storeModule}/setAttendee`, {
    phone: getInternationalPhoneValue(
      phoneData?.phoneNumber ?? phoneData?.e164,
      phoneData,
      countryCode,
    ),
  })
}
</script>

<script>
export default {
  name: 'BookingForAnotherPerson',
}
</script>

<style lang="scss">
@mixin booking-for-another-person-block {
  .am-bfap {
    width: 100%;
    box-sizing: border-box;
    border: 1px solid var(--am-c-inp-border, #d1d5d7);
    border-radius: 8px;
    padding: 12px 16px;
    margin: 0 0 24px;

    &--active {
      border-color: var(--am-c-primary, #1246d6);
    }

    &__toggle {
      display: flex;
      align-items: flex-start;
      gap: 12px;

      .am-switch-wrapper {
        flex: 0 0 auto;
        line-height: 1;
      }

      &-text {
        display: flex;
        flex-direction: column;
        gap: 2px;
        cursor: pointer;
      }

      &-title {
        font-family: var(--am-font-family);
        font-size: 15px;
        font-weight: 500;
        line-height: 1.4;
        color: var(--am-c-main-text);
      }

      &-description {
        font-family: var(--am-font-family);
        font-size: 13px;
        font-weight: 400;
        line-height: 1.4;
        color: var(--am-c-main-text);
        opacity: 0.6;
      }
    }

    &__fields {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      margin-top: 16px;

      .el-form-item.am-bfap__item {
        width: calc(50% - 6px);
        margin-bottom: 16px;

        .el-form-item__label {
          display: inline-block;
          color: var(--am-c-main-text);
          font-family: var(--am-font-family);
          font-weight: 500;
          line-height: unset;
          padding: 0;
          margin-bottom: 4px;
        }

        .el-form-item__error {
          color: var(--am-c-error);
        }

        &.is-required .el-form-item__label {
          padding-left: 10px;
        }
      }
    }

    &--narrow {
      .am-bfap__fields .el-form-item.am-bfap__item {
        width: 100%;
      }
    }

    &.am-rtl {
      .am-bfap__toggle-text {
        text-align: right;
      }

      .am-bfap__fields .el-form-item.am-bfap__item.is-required .el-form-item__label {
        padding-left: 0;
        padding-right: 10px;

        &:before {
          right: 0;
          left: unset;
        }
      }
    }
  }
}

.amelia-v2-booking #amelia-container {
  @include booking-for-another-person-block;
}

#amelia-app-backend-new #amelia-container {
  @include booking-for-another-person-block;
}
</style>
