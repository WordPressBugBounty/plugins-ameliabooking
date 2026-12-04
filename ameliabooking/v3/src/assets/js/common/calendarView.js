import moment from 'moment'
import { getFrontedShortDateWithWeekday } from './date'

// Weeks the List view shows at a time
const CALENDAR_PERIOD_WEEKS = 4

const CALENDAR_PERIOD_DAYS = CALENDAR_PERIOD_WEEKS * 7

// Weeks of the four week blocks that the List view loads, up to the block with the date. Counted
// from yesterday, as the date of the slots can be a day behind the browser in another time zone.
function useCalendarPeriodWeeks(date) {
  let days = moment(date, 'YYYY-MM-DD').diff(moment().subtract(1, 'days').startOf('day'), 'days')

  return (Math.floor(Math.max(0, days) / CALENDAR_PERIOD_DAYS) + 1) * CALENDAR_PERIOD_WEEKS
}

// "Today" or "Tomorrow" when the date is one of them, and the short date
function useListDayTitle(date, todayLabel, tomorrowLabel) {
  let day = ''

  if (todayLabel && date === moment().format('YYYY-MM-DD')) {
    day = todayLabel
  } else if (tomorrowLabel && date === moment().add(1, 'days').format('YYYY-MM-DD')) {
    day = tomorrowLabel
  }

  return {
    day: day,
    date: getFrontedShortDateWithWeekday(date),
  }
}

export { CALENDAR_PERIOD_WEEKS, useCalendarPeriodWeeks, useListDayTitle }
