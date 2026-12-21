import { computed, ref } from 'vue'
import { parsePhoneNumberFromString } from 'libphonenumber-js'
import { settings } from '../../../plugins/settings'
import { useLicence } from '../common/licence'
import { useEmptyCustomFieldValue } from './customFields'

function useDefaultAttendee() {
  return {
    firstName: '',
    lastName: '',
    email: '',
    phone: '',
    countryPhoneIso: '',
    customFields: {},
  }
}

function useStoredFlag(value) {
  return value === true || value === 1 || value === '1' || value === 'true'
}

function useBookingForAnotherPersonState() {
  return {
    bookingForAnotherPerson: false,
    attendee: useDefaultAttendee(),
  }
}

const bookingForAnotherPersonGetters = {
  getBookingForAnotherPerson(state) {
    return useStoredFlag(state.bookingForAnotherPerson)
  },

  getAttendee(state) {
    return state.attendee || useDefaultAttendee()
  },
}

const bookingForAnotherPersonMutations = {
  setBookingForAnotherPerson(state, payload) {
    state.bookingForAnotherPerson = payload
  },

  setAttendee(state, payload) {
    state.attendee = { ...(state.attendee || useDefaultAttendee()), ...payload }
  },
}

function useBookingForAnotherPersonEnabled() {
  const licence = useLicence()

  return (
    !licence.isLite &&
    !licence.isStarter &&
    !!settings.featuresIntegrations?.bookingForAnotherPerson?.enabled
  )
}

function useBookingForAnotherPersonActive(store, module) {
  return (
    useBookingForAnotherPersonEnabled() && !!store.getters[`${module}/getBookingForAnotherPerson`]
  )
}

function useAttendeeCustomFieldValue(store, module, id, type) {
  const values = store.getters[`${module}/getAttendee`].customFields || {}

  return id in values ? values[id] : useEmptyCustomFieldValue(type)
}

function useCustomerCustomFieldModel(store, module, id, type, bookerModel) {
  return computed({
    get: () =>
      useBookingForAnotherPersonActive(store, module)
        ? useAttendeeCustomFieldValue(store, module, id, type)
        : bookerModel.get(),
    set: (value) => {
      if (!useBookingForAnotherPersonActive(store, module)) {
        bookerModel.set(value)

        return
      }

      store.commit(`${module}/setAttendee`, {
        customFields: {
          ...store.getters[`${module}/getAttendee`].customFields,
          [id]: value,
        },
      })
    },
  })
}

function useAttendeeCustomerCustomFields(store, module, fields, definitions) {
  return Object.fromEntries(
    Object.entries(fields).map(([key, field]) => {
      const id = field.id ?? key

      if (definitions[id]?.saveType !== 'customer') {
        return [key, field]
      }

      return [key, { ...field, value: useAttendeeCustomFieldValue(store, module, id, field.type) }]
    }),
  )
}

function useAttendeeFormData(store, module) {
  const attendeeField = (key) =>
    computed({
      get: () => store.getters[`${module}/getAttendee`][key],
      set: (val) => {
        store.commit(`${module}/setAttendee`, { [key]: val ? val : '' })
      },
    })

  return {
    attendeeFirstName: attendeeField('firstName'),
    attendeeLastName: attendeeField('lastName'),
    attendeeEmail: attendeeField('email'),
    attendeePhone: attendeeField('phone'),
  }
}

function useAttendeeFormRules(store, module, labels) {
  const phoneError = ref(false)

  const rules = {
    attendeeFirstName: [
      {
        required: true,
        whitespace: true,
        message: labels.enter_first_name_warning,
        trigger: 'submit',
      },
    ],
    attendeeLastName: [
      {
        required: true,
        whitespace: true,
        message: labels.enter_last_name_warning,
        trigger: 'submit',
      },
    ],
    attendeeEmail: [
      {
        type: 'email',
        message: labels.enter_valid_email_warning,
        trigger: 'submit',
      },
    ],
    attendeePhone: [
      {
        validator: (rule, value, callback) => {
          const countryIso = store.getters[`${module}/getAttendee`].countryPhoneIso

          phoneError.value =
            !!value &&
            !parsePhoneNumberFromString(
              value,
              countryIso ? countryIso.toUpperCase() : undefined,
            )?.isValid()

          if (phoneError.value) {
            callback(new Error(labels.enter_valid_phone_warning))
          } else {
            callback()
          }
        },
        trigger: 'submit',
      },
    ],
  }

  return { rules, phoneError }
}

function useBookingForAnotherPersonLabels(labelsDisplay) {
  const keys = [
    'booking_for_another_person',
    'booking_for_another_person_description',
    'attendee_first_name_colon',
    'attendee_last_name_colon',
    'attendee_email_colon',
    'attendee_phone_colon',
    'enter_first_name',
    'enter_last_name',
    'enter_email',
    'enter_phone',
    'no_results_found',
    'whatsapp_opt_in_text',
  ]

  return computed(() => Object.fromEntries(keys.map((key) => [key, labelsDisplay(key)])))
}

function useAttendeeRequestData(store, module) {
  if (!useBookingForAnotherPersonActive(store, module)) {
    return null
  }

  const attendee = store.getters[`${module}/getAttendee`]

  const email = attendee.email ? attendee.email.trim() : ''

  return {
    firstName: attendee.firstName ? attendee.firstName.trim() : '',
    lastName: attendee.lastName ? attendee.lastName.trim() : '',
    email: email || null,
    phone: attendee.phone || null,
    countryPhoneIso: attendee.phone && attendee.countryPhoneIso ? attendee.countryPhoneIso : null,
  }
}

function usePersonName(person) {
  return person ? `${person.firstName || ''} ${person.lastName || ''}`.trim() : ''
}

function useBookedByText(labels, bookedBy) {
  const name = usePersonName(bookedBy)

  return name ? `${labels.booked_by_colon} ${name}` : ''
}

function useBookedForText(labels, attendee) {
  const name = usePersonName(attendee)

  return name ? `${labels.booked_for_colon} ${name}` : ''
}

function useBookedForName(response) {
  const booker = response?.bookedBy
  const attendee = response?.customer

  return booker && attendee && booker.id !== attendee.id ? usePersonName(attendee) : ''
}

export {
  useDefaultAttendee,
  useStoredFlag,
  useBookingForAnotherPersonState,
  bookingForAnotherPersonGetters,
  bookingForAnotherPersonMutations,
  useBookingForAnotherPersonEnabled,
  useBookingForAnotherPersonActive,
  useCustomerCustomFieldModel,
  useAttendeeCustomerCustomFields,
  useAttendeeFormData,
  useAttendeeFormRules,
  useBookingForAnotherPersonLabels,
  useAttendeeRequestData,
  usePersonName,
  useBookedByText,
  useBookedForText,
  useBookedForName,
}
