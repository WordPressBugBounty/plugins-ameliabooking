import moment from 'moment'

// The Customize preview has free slots on the same days in Month and List: four weeks from today,
// without these days (counted from today)
const PREVIEW_DAYS = 28

const PREVIEW_UNAVAILABLE_DAYS = [2, 3, 9, 10, 16, 23, 24]

const PREVIEW_LIST_TIMES = ['09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '12:00', '12:30']

function usePreviewDayAvailable(dayIndex) {
  return dayIndex < PREVIEW_DAYS && !PREVIEW_UNAVAILABLE_DAYS.includes(dayIndex)
}

// List view days of the four weeks, each with some of the sample times
function usePreviewListDays(busyTimes = [], waitingTime = '') {
  let days = []

  for (let i = 0; i < PREVIEW_DAYS; i++) {
    if (!usePreviewDayAvailable(i)) {
      continue
    }

    let times = PREVIEW_LIST_TIMES.filter((time, index) => (index + i) % 3 !== 0)

    let slots = times.map((time) => ({ time: time, waiting: false, busy: false }))

    busyTimes
      .filter((time) => !times.includes(time))
      .forEach((time) => slots.push({ time: time, waiting: false, busy: true }))

    if (waitingTime && i === 1) {
      slots.push({ time: waitingTime, waiting: true, busy: false, peopleWaiting: 2 })
    }

    days.push({
      date: moment().add(i, 'days').format('YYYY-MM-DD'),
      slots: slots.sort((a, b) => a.time.localeCompare(b.time)),
    })
  }

  return days
}

export { usePreviewDayAvailable, usePreviewListDays }
