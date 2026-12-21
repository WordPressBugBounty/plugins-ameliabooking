import { useTimeInSeconds } from './date'
import { useCart, useCartItem } from '../public/cart'
import { useSortedDateStrings } from './helper'
import { settings } from '../../../plugins/settings'
import { checkLimitPerEmployee, sortForEmployeeSelection } from './employee'
import { getServicePrices } from '../public/catalog'
import { useFormattedPrice } from './formatting'

const globalSettings = reactive(window.wpAmeliaSettings)

function useEmployeeService(store, serviceId, employeeId) {
  let entitiesRelations = store.getters['entities/getEntitiesRelations']

  let service = store.getters['entities/getService'](serviceId)

  let employeeService = employeeId
    ? store.getters['entities/getEmployeeService'](employeeId, serviceId)
    : service

  let employees = store.getters['entities/filteredEmployees'](store.getters['booking/getSelection'])

  let arrPrice = []

  if (service) {
    arrPrice.push(...getServicePrices(service))
  }

  if (employeeId) {
    if (employeeService) {
      arrPrice.push(...getServicePrices(employeeService))
    }
  } else {
    employees.forEach((employee) => {
      if (employee.id in entitiesRelations && serviceId in entitiesRelations[employee.id]) {
        let eService = employee.serviceList.find((service) => service.id === serviceId)
        if (eService) {
          arrPrice.push(...getServicePrices(eService))
        }
      }
    })
  }

  let serviceMinPrice = arrPrice.reduce((prev, curr) => {
    return curr < prev ? curr : prev
  }, arrPrice[0])

  let serviceMaxPrice = arrPrice.reduce((prev, curr) => {
    return curr > prev ? curr : prev
  }, arrPrice[0])

  let price =
    serviceMinPrice !== serviceMaxPrice
      ? `${useFormattedPrice(serviceMinPrice, !globalSettings.payments.hideCurrencySymbolFrontend)} - ${useFormattedPrice(serviceMaxPrice, !globalSettings.payments.hideCurrencySymbolFrontend)}`
      : useFormattedPrice(serviceMinPrice, !globalSettings.payments.hideCurrencySymbolFrontend)

  return Object.assign({}, service, {
    price: employeeService.price,
    formatedPrice: price,
    minCapacity: employeeService.minCapacity,
    maxCapacity: employeeService.maxCapacity,
    customPricing: employeeService.customPricing,
    isServiceFree: serviceMinPrice === 0 && serviceMaxPrice === 0,
  })
}

function useChangedBookingPrice(appointment, savedAppointment, booking, service) {
  let isChangedBookingService =
    savedAppointment && savedAppointment.serviceId !== appointment.serviceId

  let savedBooking =
    savedAppointment && booking.id
      ? savedAppointment.bookings.find((i) => i.id === booking.id)
      : null

  let isChangedBookingPersons =
    savedBooking &&
    savedBooking.persons !== booking.persons &&
    service.customPricing.enabled === 'person'

  let isChangedBookingDuration =
    savedBooking &&
    (booking.duration === null ? service.duration : booking.duration) !== savedBooking.duration &&
    service.customPricing.enabled === 'duration'

  return isChangedBookingService || isChangedBookingPersons || isChangedBookingDuration
}

function useAppointmentServicePrice(service, persons, duration, price = null) {
  if (service.customPricing.enabled === 'duration' && duration in service.customPricing.durations) {
    return service.customPricing.durations[duration].price
  } else if (service.customPricing.enabled === 'person') {
    let lastRange = Object.keys(service.customPricing.persons)[
      Object.keys(service.customPricing.persons).length - 1
    ]

    for (let range in service.customPricing.persons) {
      if (
        persons >= service.customPricing.persons[range].from &&
        (range !== lastRange ? persons <= parseInt(range) : true)
      ) {
        return service.customPricing.persons[range].price
      }
    }
  } else if (price !== null && service.customPricing.enabled === 'period') {
    return price
  }

  return service.price
}

function useAppointmentServiceAmount(employeeService, persons, duration, price) {
  return (
    useAppointmentServicePrice(employeeService, persons, duration, price) *
    (employeeService.aggregatedPrice ? persons : 1)
  )
}

function useCapacity(employeeServices) {
  let options = {
    availability: false,
    min: 0,
    max: 0,
  }

  let serviceMinCapacity = 0

  if (employeeServices.length && employeeServices.length > 1) {
    employeeServices.forEach((service) => {
      serviceMinCapacity = service.minCapacity

      options.availability =
        service.bringingAnyone &&
        service.maxCapacity > 1 &&
        (service.maxExtraPeople === null || service.maxExtraPeople > 0)

      if (service.maxCapacity > options.max || options.max === 0) {
        options.max =
          service.maxExtraPeople !== null ? service.maxExtraPeople + 1 : service.maxCapacity
      }

      if (options.min < service.minCapacity) {
        options.min = settings.appointments.allowBookingIfNotMin ? 1 : service.minCapacity
      }
    })
  } else if (employeeServices.length && employeeServices.length === 1) {
    let service = employeeServices[0]

    serviceMinCapacity = service.minCapacity

    options.availability =
      service.bringingAnyone &&
      service.maxCapacity > 1 &&
      (service.maxExtraPeople === null || service.maxExtraPeople > 0)
    options.min = settings.appointments.allowBookingIfNotMin ? 1 : service.minCapacity
    options.max =
      service.maxExtraPeople !== null && service.maxExtraPeople < service.maxCapacity
        ? service.maxExtraPeople + 1
        : service.maxCapacity
  }

  if (settings.appointments.openedBookingAfterMin) {
    options.min = serviceMinCapacity
  }

  let additionalPeople = settings.appointments.bringingAnyoneLogic === 'additional'

  options.max = options.max > 1 ? options.max - (additionalPeople ? 1 : 0) : options.max
  options.min = options.min > 0 ? options.min - (additionalPeople ? 1 : 0) : options.min

  return options
}

function usePaymentError(store, message) {
  store.commit('booking/setError', message)
}

function usePrepaidPrice(store) {
  let type = store.getters['bookableType/getType']
    ? store.getters['bookableType/getType']
    : store.getters['booking/getBookableType']

  let entity = null

  switch (type) {
    case 'appointment':
      let appointmentPrice = 0

      useCart(store).forEach((item) => {
        if ((item.serviceId && item.serviceId in item.services) || item.packageId) {
          entity = store.getters['entities/getService'](item.serviceId)

          let prepaidCount = 1

          if (entity.recurringPayment) {
            prepaidCount =
              entity.recurringPayment > item.services[item.serviceId].list.length
                ? item.services[item.serviceId].list.length
                : entity.recurringPayment
          }

          appointmentPrice += useAppointmentExtrasAmount(
            entity,
            item.services[item.serviceId].list.slice(0, prepaidCount),
          )

          item.services[item.serviceId].list.slice(0, prepaidCount).forEach((appointment) => {
            appointmentPrice += useAppointmentServiceAmount(
              useEmployeeService(store, entity.id, appointment.providerId),
              appointment.persons,
              appointment.duration,
              appointment.price,
            )
          })
        }
      })

      return appointmentPrice
    case 'package':
      let price = 0

      if (useCart(store)[0].packageId) {
        entity = store.getters['entities/getPackage'](useCart(store)[0].packageId)

        price = entity.price
      }

      return price
    case 'event':
      entity = store.getters['eventEntities/getEvent'](
        store.getters['eventBooking/getSelectedEventId'],
      )

      let eventPrice = 0

      if (entity.customPricing) {
        let tickets = store.getters['tickets/getTicketsData']

        tickets.forEach((t) => {
          eventPrice += t.price * t.persons
        })

        return eventPrice
      }

      let persons = store.getters['persons/getPersons']

      return entity.price * persons
  }
}

function useDuration(serviceDuration, extras) {
  let duration = serviceDuration

  extras.forEach((extra) => {
    duration += extra.duration * extra.quantity
  })

  return duration
}

function useCalendarEvents(slots, waitingSlots) {
  let calendarSlotsValues = []

  let dates = Object.keys(slots)

  if (waitingSlots) {
    dates = [...new Set([...dates, ...Object.keys(waitingSlots)])]
  }

  useSortedDateStrings(dates).forEach((date) => {
    calendarSlotsValues.push({
      title: 'e',
      start: date,
      display: 'background',
      extendedProps: {
        slotsTotal: 100,
        slotsAvailable: 1,
        slots: date in slots ? slots[date] : {},
      },
    })
  })

  return calendarSlotsValues
}

function useServices(store) {
  let type = store.getters['booking/getBookableType']

  let services = null

  switch (type) {
    case 'appointment': {
      services = store.getters['entities/getServices']

      break
    }

    case 'package': {
      let packages = store.getters['entities/getPackages']

      let packagesServices = {}

      packages.forEach((pack) => {
        pack.bookable.forEach((book) => {
          packagesServices[book.service.id] = book.service
        })
      })

      services = Object.values(packagesServices)

      break
    }
  }

  return services
}

function useBusySlots(store) {
  let cartItem = useCartItem(store)

  let activeAppointment = cartItem.services[cartItem.serviceId].list[cartItem.index]

  let busySlots = store.getters['booking/getMultipleAppointmentsOccupied']

  return busySlots[activeAppointment.date] ? Object.keys(busySlots[activeAppointment.date]) : []
}

function isSlotOccupiedBySelection(inspectedStart, inspectedEnd, occupiedStart, occupiedEnd) {
  return !(inspectedEnd <= occupiedStart || inspectedStart >= occupiedEnd)
}

// Appointments booked within a package have no duration of their own, so the service duration
// is the one that gets booked - without it, they would occupy no time at all
function useSelectionDuration(booking, service) {
  return (
    (booking.duration ? booking.duration : service.duration) +
    booking.extras
      .filter((e) => e.quantity && e.duration)
      .map((e) => e.duration)
      .reduce((fullDuration, duration) => fullDuration + duration, 0)
  )
}

// Free times of the active appointment's date, or of the given date (List view lists many dates at once)
function useAvailableSlots(store, date = null) {
  let cart = store.getters['booking/getAllMultipleAppointments']

  let cartIndex = store.getters['booking/getCartItemIndex']

  let activeAppointment =
    cart[cartIndex].services[cart[cartIndex].serviceId].list[cart[cartIndex].index]

  let services = useServices(store)

  let targetDate = date || activeAppointment.date

  if (targetDate) {
    let selectedSlots = []

    cart.forEach((cartItem, selectedCartIndex) => {
      for (let serviceId in cartItem.services) {
        let service = services.find((i) => i.id === parseInt(serviceId))

        cartItem.services[serviceId].list.forEach((i, selectedListIndex) => {
          let isCurrentAppointment =
            selectedCartIndex === parseInt(cartIndex) &&
            selectedListIndex === parseInt(cart[cartIndex].index) &&
            (cartItem.packageId ? parseInt(cartItem.serviceId) === parseInt(serviceId) : true)

          if (i.date && i.date === targetDate && i.time && !isCurrentAppointment) {
            selectedSlots.push({
              providerId: i.providerId,
              time: i.time,
              duration: useSelectionDuration(i, service),
              timeAfter: service.timeAfter,
              timeBefore: service.timeBefore,
            })
          }
        })
      }
    })

    let targetService = services.find((i) => i.id === cart[cartIndex].serviceId)

    let targetDuration = useSelectionDuration(activeAppointment, targetService)

    // Date may only exist in waiting list slots (not in regular slots) — guard against undefined
    if (!(targetDate in cart[cartIndex].services[cart[cartIndex].serviceId].slots)) {
      return []
    }

    let defaultSlots = Object.keys(
      cart[cartIndex].services[cart[cartIndex].serviceId].slots[targetDate],
    )

    let availableSlots = {}

    for (let i = 0; i < defaultSlots.length; i++) {
      let slotEmployeesIds = cart[cartIndex].services[cart[cartIndex].serviceId].slots[targetDate][
        defaultSlots[i]
      ].map((j) => parseInt(j.e))

      let targetSlotSeconds = useTimeInSeconds(defaultSlots[i])

      let occupiedSlotsCounter = 0

      let occupiedSlotsEmployeesIds = []

      for (let j = 0; j < selectedSlots.length; j++) {
        let selectedSlotSeconds = useTimeInSeconds(selectedSlots[j].time)

        if (
          isSlotOccupiedBySelection(
            targetSlotSeconds - targetService.timeBefore,
            targetSlotSeconds + targetDuration + targetService.timeAfter,
            selectedSlotSeconds - selectedSlots[j].timeBefore,
            selectedSlotSeconds + selectedSlots[j].duration + selectedSlots[j].timeAfter,
          )
        ) {
          occupiedSlotsCounter++

          if (selectedSlots[j].providerId) {
            occupiedSlotsEmployeesIds.push(selectedSlots[j].providerId)
          }
        }
      }

      if (
        occupiedSlotsEmployeesIds.length
          ? slotEmployeesIds.some((value) => !occupiedSlotsEmployeesIds.includes(value))
          : occupiedSlotsCounter <
            cart[cartIndex].services[cart[cartIndex].serviceId].slots[targetDate][defaultSlots[i]]
              .length
      ) {
        availableSlots[defaultSlots[i]] = targetSlotSeconds
      }
    }

    return useSortedDateStrings(Object.keys(availableSlots))
  }

  return 'slots' in activeAppointment ? activeAppointment.slots : []
}

function useFillAppointments(store) {
  let cartItem = useCartItem(store)

  if (
    !cartItem.packageId &&
    Object.keys(cartItem.services).length === 1 &&
    cartItem.services[cartItem.serviceId].list.length === 1
  ) {
    let booking = cartItem.services[cartItem.serviceId].list[0]

    if (!booking.providerId && booking.date && booking.time) {
      // Check if waiting list slot with pre-selected provider
      let isWaitingListSlot = store.getters['appointmentWaitingListOptions/getIsWaitingListSlot']
      let waitingListOptions = store.getters['appointmentWaitingListOptions/getWaitingListOptions']

      if (isWaitingListSlot && waitingListOptions.selectedProviderId) {
        // Use the provider ID that was stored when the waiting list slot was selected
        booking.providerId = waitingListOptions.selectedProviderId
      } else {
        // Derive employeesIds. If a waiting list slot is selected (not present in regular slots),
        // pull provider data from occupied structure instead of slots.
        let slotDataArray = null

        if (
          isWaitingListSlot &&
          booking.date &&
          booking.time &&
          (!(booking.date in cartItem.services[cartItem.serviceId].slots) ||
            !(booking.time in cartItem.services[cartItem.serviceId].slots[booking.date])) &&
          booking.date in cartItem.services[cartItem.serviceId].occupied &&
          booking.time in cartItem.services[cartItem.serviceId].occupied[booking.date]
        ) {
          // Waiting list slot: use occupied data (fully booked original appointment rows)
          const serviceId = parseInt(cartItem.serviceId)
          slotDataArray = cartItem.services[cartItem.serviceId].occupied[booking.date][
            booking.time
          ].filter((p) => p.s === serviceId)
        } else if (
          booking.date &&
          booking.time &&
          booking.date in cartItem.services[cartItem.serviceId].slots &&
          booking.time in cartItem.services[cartItem.serviceId].slots[booking.date]
        ) {
          // Regular slot
          slotDataArray = cartItem.services[cartItem.serviceId].slots[booking.date][booking.time]
        } else {
          slotDataArray = []
        }

        let occupiedSlotEmployeesIds = !isWaitingListSlot
          ? getOccupiedSlotEmployeesIds(store, cartItem.serviceId, booking)
          : []

        let employeesIds = slotDataArray
          .map((i) => i.e)
          .filter((v, i, a) => a.indexOf(v) === i && !occupiedSlotEmployeesIds.includes(v))

        if (!employeesIds.length) {
          employeesIds = slotDataArray.map((i) => i.e).filter((v, i, a) => a.indexOf(v) === i)
        }

        if (settings.roles.limitPerEmployee.enabled) {
          let chosenEmployees = store.getters['booking/getAllMultipleAppointments'].map(
            (a) => Object.values(a.services)[0].list[0],
          )
          let appCount = store.getters['booking/getMultipleAppointmentsAppCount'](
            cartItem.serviceId,
          )
          let result = checkLimitPerEmployee(
            employeesIds,
            0,
            [],
            booking,
            appCount,
            chosenEmployees,
            cartItem.serviceId,
          )
          if (result.bookingFailed !== null) {
            return { booking: result.bookingFailed, serviceId: parseInt(cartItem.serviceId) }
          }
          employeesIds = result.employeeIds
        }

        if (settings.appointments.employeeSelection === 'random') {
          booking.providerId = employeesIds[Math.floor(Math.random() * employeesIds.length + 1) - 1]
        } else {
          employeesIds = sortForEmployeeSelection(store, employeesIds, cartItem.serviceId)
          booking.providerId = employeesIds[0]
        }
      }
    }

    if (!booking.locationId && booking.date && booking.time) {
      let isWaitingListSlot = store.getters['appointmentWaitingListOptions/getIsWaitingListSlot']

      let slotRows = null
      if (
        isWaitingListSlot &&
        (!(booking.date in cartItem.services[cartItem.serviceId].slots) ||
          !(booking.time in cartItem.services[cartItem.serviceId].slots[booking.date])) &&
        booking.date in cartItem.services[cartItem.serviceId].occupied &&
        booking.time in cartItem.services[cartItem.serviceId].occupied[booking.date]
      ) {
        // Waiting list slot: derive possible locations from occupied data
        const serviceId = parseInt(cartItem.serviceId)
        slotRows = cartItem.services[cartItem.serviceId].occupied[booking.date][
          booking.time
        ].filter((p) => p.s === serviceId)
      } else if (
        booking.date in cartItem.services[cartItem.serviceId].slots &&
        booking.time in cartItem.services[cartItem.serviceId].slots[booking.date]
      ) {
        slotRows = cartItem.services[cartItem.serviceId].slots[booking.date][booking.time]
      } else {
        slotRows = []
      }

      let locationsIds = slotRows.filter((r) => r.e === booking.providerId).map((r) => r.l)

      booking.locationId = locationsIds.length
        ? getPreferredEntityId(
            cartItem.services[cartItem.serviceId].slots[booking.date] || {},
            booking.date in cartItem.services[cartItem.serviceId].occupied
              ? cartItem.services[cartItem.serviceId].occupied[booking.date]
              : {},
            booking.time,
            booking.providerId,
            locationsIds,
            'l',
          )
        : null
    }

    let slots = store.getters['booking/getMultipleAppointmentsSlots']

    let existingApp =
      booking.date in slots &&
      booking.time in slots[booking.date] &&
      slots[booking.date][booking.time].length > 0
        ? slots[booking.date][booking.time].find((s) => s.e === booking.providerId)
        : null

    store.commit(
      'booking/setMultipleAppointmentsExistingApp',
      existingApp && existingApp.c && existingApp.c > 0,
    )

    booking.price = existingApp && 'p' in existingApp ? existingApp.p : null
  } else {
    let chosenEmployees = []

    for (let serviceId of Object.keys(cartItem.services)) {
      if (
        cartItem.services[serviceId].list.length &&
        cartItem.services[serviceId].list.filter((i) => i.date && i.time).length
      ) {
        let bookingFailed = setPreferredEntitiesData(
          cartItem.services[serviceId],
          store,
          serviceId,
          chosenEmployees,
        )

        if (bookingFailed !== null) {
          return { booking: bookingFailed, serviceId: parseInt(serviceId) }
        }
        chosenEmployees = chosenEmployees.concat(
          cartItem.services[serviceId].list.map((l) => {
            return {
              date: l.date,
              providerId: l.providerId,
              serviceId: serviceId,
              existingApp: 'existingApp' in l && l.existingApp,
              price: l.price,
            }
          }),
        )
      }
    }
  }

  let activeItemServices = cartItem.services

  Object.keys(activeItemServices).forEach((serviceId) => {
    if (activeItemServices[serviceId].list.filter((i) => i.date && i.time).length) {
      activeItemServices[serviceId].list.forEach((booking) => {
        if (booking.date && booking.time) {
          setProviderServicePrice(store, booking.providerId, serviceId, booking.persons)
        }
      })
    }
  })

  return null
}

function getOccupiedSlotEmployeesIds(store, serviceId, booking) {
  let cart = useCart(store)

  let services = useServices(store)

  let targetService = services.find((i) => i.id === parseInt(serviceId))

  let targetSlotSeconds = useTimeInSeconds(booking.time)

  let targetDuration = useSelectionDuration(booking, targetService)

  let occupiedSlotEmployeesIds = []

  cart.forEach((item) => {
    item.services[item.serviceId].list.forEach((slot) => {
      if (slot.providerId && slot.date && slot.time && booking.date === slot.date) {
        let selectedService = services.find((i) => i.id === item.serviceId)

        let selectedSlotSeconds = useTimeInSeconds(slot.time)

        let selectedDuration = useSelectionDuration(slot, selectedService)

        if (
          isSlotOccupiedBySelection(
            targetSlotSeconds - targetService.timeBefore,
            targetSlotSeconds + targetDuration + targetService.timeAfter,
            selectedSlotSeconds - selectedService.timeBefore,
            selectedSlotSeconds + selectedDuration + selectedService.timeAfter,
          )
        ) {
          occupiedSlotEmployeesIds.push(slot.providerId)
        }
      }
    })
  })

  return [...new Set(occupiedSlotEmployeesIds)].map((i) => parseInt(i))
}

function setProviderServicePrice(store, employeeId, serviceId, persons) {
  let employee = store.getters['entities/getUnfilteredEmployee'](employeeId)

  let service = employee.serviceList.find((i) => i.id === parseInt(serviceId))

  service.duration = store.getters['booking/getDuration']

  service.price = useAppointmentServicePrice(service, persons, store.getters['booking/getDuration'])
}

function useAppointmentExtraAmount(service, selectedExtra, persons) {
  let extra = service.extras.find((item) => item.id === parseInt(selectedExtra.extraId))

  if (extra) {
    let extraAggregatedPrice =
      extra.aggregatedPrice === null ? service.aggregatedPrice : extra.aggregatedPrice

    return extra.price * selectedExtra.quantity * (extraAggregatedPrice ? persons : 1)
  }

  return 0
}

function useAppointmentExtrasAmount(service, appointments) {
  let amount = 0

  appointments.forEach((appointment) => {
    if (appointment.extras) {
      appointment.extras.forEach((selectedExtra) => {
        amount += useAppointmentExtraAmount(service, selectedExtra, appointment.persons)
      })
    }
  })

  return amount
}

function setPreferredEntitiesData(bookings, store, serviceId, chosenEmployees) {
  let isPackage = !!useCartItem(store).packageId

  let allEmployeesIds =
    isPackage && bookings.providerId ? [bookings.providerId] : getAllEntitiesIds(bookings, 'e')

  let locationsIds = getAllEntitiesIds(bookings, 'l')

  let isSingleEmployee = allEmployeesIds.length === 1

  let isSingleLocation = locationsIds.length === 1

  let appCount = store.getters['booking/getMultipleAppointmentsAppCount'](serviceId)

  for (let bookingIndex = 0; bookingIndex < bookings.list.length; bookingIndex++) {
    let booking = bookings.list[bookingIndex]

    if (booking.date && booking.time) {
      let occupiedSlotEmployeesIds = !booking.providerId
        ? getOccupiedSlotEmployeesIds(store, serviceId, booking)
        : []

      let employeesIds = sortForEmployeeSelection(
        store,
        allEmployeesIds.filter((x) => !occupiedSlotEmployeesIds.includes(x)),
        serviceId,
      )

      if (!employeesIds.length) {
        employeesIds = sortForEmployeeSelection(store, allEmployeesIds, serviceId)
      }

      if (settings.roles.limitPerEmployee.enabled) {
        let result = checkLimitPerEmployee(
          employeesIds,
          bookingIndex,
          bookings.list,
          booking,
          appCount,
          chosenEmployees,
          serviceId,
        )
        if (result.bookingFailed !== null) {
          return result.bookingFailed
        }
        employeesIds = result.employeeIds
      }

      if (!locationsIds.length && isSingleEmployee) {
        booking.providerId = employeesIds[0]

        booking.locationId = null
      } else if (!locationsIds.length && !isSingleEmployee) {
        booking.locationId = null

        outsideLoop: for (let i = 0; i < employeesIds.length; i++) {
          for (let j = 0; j < bookings.slots[booking.date][booking.time].length; j++) {
            if (bookings.slots[booking.date][booking.time][j].e === employeesIds[i]) {
              booking.providerId = employeesIds[i]

              break outsideLoop
            }
          }
        }
      } else if (isSingleLocation && isSingleEmployee) {
        booking.providerId = employeesIds[0]

        booking.locationId = locationsIds[0]
      } else if (!isSingleLocation && isSingleEmployee) {
        booking.providerId = employeesIds[0]

        booking.locationId = getPreferredEntityId(
          bookings.slots[booking.date],
          booking.date in bookings.occupied ? bookings.occupied[booking.date] : {},
          booking.time,
          booking.providerId,
          locationsIds,
          'l',
        )
      } else if (isSingleLocation && !isSingleEmployee) {
        booking.locationId = locationsIds[0]

        const preferredProviderId = getPreferredEntityId(
          bookings.slots[booking.date],
          booking.date in bookings.occupied ? bookings.occupied[booking.date] : {},
          booking.time,
          booking.locationId,
          employeesIds,
          'e',
        )

        booking.providerId = employeesIds.includes(preferredProviderId)
          ? preferredProviderId
          : employeesIds[0]
      } else {
        let setEntities = false
        outsideLoop: for (let j = 0; j < employeesIds.length; j++) {
          for (let i = 0; i < locationsIds.length; i++) {
            let isPreferred = isPreferredLocationAndEmployee(
              bookings.slots[booking.date],
              booking.date in bookings.occupied ? bookings.occupied[booking.date] : {},
              booking.time,
              locationsIds[i],
              employeesIds[j],
            )

            if (isPreferred) {
              booking.providerId = employeesIds[j]

              booking.locationId = locationsIds[i]

              setEntities = true

              break outsideLoop
            }
          }
        }

        if (!setEntities) {
          outsideLoop2: for (let j = 0; j < employeesIds.length; j++) {
            for (let i = 0; i < locationsIds.length; i++) {
              for (let k = 0; k < bookings.slots[booking.date][booking.time].length; k++) {
                if (
                  bookings.slots[booking.date][booking.time][k].e === employeesIds[j] &&
                  bookings.slots[booking.date][booking.time][k].l === locationsIds[i]
                ) {
                  booking.providerId = employeesIds[j]

                  booking.locationId = locationsIds[i]

                  break outsideLoop2
                }
              }
            }
          }
        }
      }

      if (!isPackage) {
        store.commit('booking/setMultipleAppointmentsServiceProvider', booking.providerId)
      }

      let slots = store.getters['booking/getMultipleAppointmentsSlots']

      let existingApp =
        booking.date in slots &&
        booking.time in slots[booking.date] &&
        slots[booking.date][booking.time].length > 0
          ? slots[booking.date][booking.time].find((s) => s.e === booking.providerId)
          : null

      bookings.list[bookingIndex].existingApp = existingApp && existingApp.c && existingApp.c > 0

      store.commit('booking/setLastBookedProviderId', {
        providerId: booking.providerId,
        fromBackend: false,
      })

      bookings.list[bookingIndex].price = existingApp && 'p' in existingApp ? existingApp.p : null
    }
  }

  return null
}

function getAllEntitiesIds(bookings, index) {
  let ids = {}

  for (let i = 0; i < bookings.list.length; i++) {
    if (bookings.list[i].date && bookings.list[i].time) {
      bookings.slots[bookings.list[i].date][bookings.list[i].time].forEach((slotData) => {
        if (slotData[index]) {
          if (!(slotData[index] in ids)) {
            ids[slotData[index]] = 0
          }

          ids[slotData[index]]++
        }
      })
    }
  }

  let sortedEntitiesIds = []

  Object.keys(ids).forEach((id) => {
    sortedEntitiesIds.push({ id: parseInt(id), quantity: ids[id] })
  })

  sortedEntitiesIds.sort((a, b) => b.quantity - a.quantity)

  return sortedEntitiesIds.map((entity) => entity.id)
}

function getPreferredEntityId(
  availableSlots,
  occupiedSlots,
  timeString,
  selectedId,
  allIds,
  targetIndex,
) {
  let searchIndex = targetIndex === 'e' ? 'l' : 'e'

  let appointmentsStarts = {}

  Object.keys(occupiedSlots).forEach((time) => {
    occupiedSlots[time].forEach((slotData) => {
      if (slotData[searchIndex] === selectedId) {
        appointmentsStarts[useTimeInSeconds(time)] = slotData[targetIndex]
      }
    })
  })

  Object.keys(availableSlots).forEach((time) => {
    availableSlots[time].forEach((slotData) => {
      if (Object.keys(slotData).length >= 3 && slotData[searchIndex] === selectedId) {
        appointmentsStarts[useTimeInSeconds(time)] = slotData[targetIndex]
      }
    })
  })

  let availableIds = []

  // Collect ids from available slots for the specific time; if time not in availableSlots (e.g., waiting list slot),
  // fall back to occupied slots data to derive potential ids.
  let timeRows =
    timeString in availableSlots && Array.isArray(availableSlots[timeString])
      ? availableSlots[timeString]
      : []

  if (!timeRows.length && timeString in occupiedSlots && Array.isArray(occupiedSlots[timeString])) {
    timeRows = occupiedSlots[timeString]
  }

  timeRows.forEach((slotData) => {
    if (slotData[searchIndex] === selectedId) {
      availableIds.push(slotData[targetIndex])
    }
  })

  if (Object.keys(appointmentsStarts).length) {
    let timeInSeconds = useTimeInSeconds(timeString)

    let closestSlot = Object.keys(appointmentsStarts).reduce((a, b) => {
      return Math.abs(b - timeInSeconds) < Math.abs(a - timeInSeconds) ? b : a
    })

    if (availableIds.indexOf(appointmentsStarts[closestSlot]) !== -1) {
      return appointmentsStarts[closestSlot]
    }
  }

  for (let i = 0; i < allIds.length; i++) {
    for (let j = 0; j < timeRows.length; j++) {
      if (timeRows[j][searchIndex] === selectedId && allIds[i] === timeRows[j][targetIndex]) {
        return timeRows[j][targetIndex]
      }
    }
  }

  return targetIndex === 'e' ? availableSlots[timeString][0][targetIndex] : null
}

function isPreferredLocationAndEmployee(
  slotsData,
  occupiedData,
  timeString,
  locationId,
  employeeId,
) {
  let isEmployeeLocation = false

  slotsData[timeString].forEach((slotData) => {
    if (slotData.e === employeeId && slotData.l === locationId) {
      isEmployeeLocation = true
    }
  })

  // inspect if employee is available on proposed location
  if (!isEmployeeLocation) {
    return false
  }

  let appointmentStarts = {
    onLocation: {},
    offLocation: {},
  }

  Object.keys(occupiedData).forEach((time) => {
    occupiedData[time].forEach((slotData) => {
      if (slotData.e === employeeId && slotData.l === locationId) {
        appointmentStarts.onLocation[useTimeInSeconds(time)] = slotData.l
      } else if (slotData.e === employeeId) {
        appointmentStarts.offLocation[useTimeInSeconds(time)] = slotData.l
      }
    })
  })

  Object.keys(slotsData).forEach((time) => {
    slotsData[time].forEach((slotData) => {
      if ('p' in slotData && slotData.e === employeeId && slotData.l === locationId) {
        appointmentStarts.onLocation[useTimeInSeconds(time)] = slotData.l
      } else if ('p' in slotData && slotData.e === employeeId) {
        appointmentStarts.offLocation[useTimeInSeconds(time)] = slotData.l
      }
    })
  })

  // inspect if employee has appointments only on proposed location, or has no appointments in that day
  if (
    (!Object.keys(appointmentStarts.onLocation).length &&
      !Object.keys(appointmentStarts.offLocation).length) ||
    (Object.keys(appointmentStarts.onLocation).length &&
      !Object.keys(appointmentStarts.offLocation).length)
  ) {
    return true
  }

  let timeInSeconds = useTimeInSeconds(timeString)

  appointmentStarts = Object.assign(appointmentStarts.onLocation, appointmentStarts.offLocation)

  let closestTime = Object.keys(appointmentStarts).reduce((a, b) => {
    return Math.abs(b - timeInSeconds) < Math.abs(a - timeInSeconds) ? b : a
  })

  return locationId === appointmentStarts[closestTime]
}

function useCheckingIfAllNotFree(store) {
  let preselected = store.getters['entities/getPreselected']

  if (preselected.show === 'packages') {
    let packages = store.getters['booking/getPackageId']
      ? [store.getters['entities/getPackage'](store.getters['booking/getPackageId'])]
      : store.getters['entities/getPackages']

    return packages.length > 0 && packages.filter((p) => p.price > 0).length === packages.length
  }

  if (!store.getters['booking/getPackageId']) {
    let services = store.getters['booking/getServiceId']
      ? [store.getters['entities/getService'](store.getters['booking/getServiceId'])]
      : store.getters['entities/getServices']

    let nonFreeServices = 0
    for (let service of services) {
      let employees = store.getters['booking/getEmployeeId']
        ? store.getters['entities/getEmployee'](store.getters['booking/getEmployeeId'])
          ? [store.getters['entities/getEmployee'](store.getters['booking/getEmployeeId'])]
          : []
        : store.getters['entities/getEmployees']

      let duration = store.getters['booking/getBookingDuration']

      let persons = store.getters['booking/getBookingPersons']

      let providers = employees.filter((eS) =>
        eS.serviceList.find(
          (s) =>
            s.id === service.id &&
            (s.price > 0 ||
              (s.customPricing &&
                ((s.customPricing.enabled === 'duration' &&
                  (Object.values(s.customPricing.durations).length ===
                    Object.values(s.customPricing.durations).filter((cp) => cp.price > 0).length ||
                    (duration && s.customPricing.durations[duration].price > 0))) ||
                  (s.customPricing.enabled === 'person' &&
                    (s.customPricing.persons.length ===
                      s.customPricing.persons.filter((cp) => cp.price > 0).length ||
                      (persons &&
                        (s.customPricing.persons.filter((cp) => cp.range >= persons).length
                          ? s.customPricing.persons.filter((cp) => cp.range >= persons)[0].price > 0
                          : s.customPricing.persons[s.customPricing.persons.length - 1].price >
                            0))))))),
        ),
      )

      if (
        providers.length ===
        employees.filter((eS) => eS.serviceList.find((s) => s.id === service.id)).length
      ) {
        nonFreeServices++
      } else {
        let extras = store.getters['booking/getSelectedExtras'].length
          ? store.getters['booking/getSelectedExtras']
          : []

        if (extras.length > 0 && extras.reduce((partialSum, a) => partialSum + a.price, 0) > 0) {
          nonFreeServices++
        }
      }
    }

    return services.length > 0 && nonFreeServices === services.length
  }

  return store.getters['entities/getPackage'](store.getters['booking/getPackageId']).price > 0
}

export {
  useCapacity,
  useAvailableSlots,
  useBusySlots,
  useFillAppointments,
  useCalendarEvents,
  useAppointmentServiceAmount,
  useAppointmentExtrasAmount,
  useAppointmentExtraAmount,
  useDuration,
  usePrepaidPrice,
  usePaymentError,
  useServices,
  useEmployeeService,
  useCheckingIfAllNotFree,
  useAppointmentServicePrice,
  useChangedBookingPrice,
}
