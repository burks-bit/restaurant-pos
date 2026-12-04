const APP_TZ = 'Asia/Manila'

const getZonedParts = (date) => {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: APP_TZ,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(date)

  const map = {}

  parts.forEach((part) => {
    map[part.type] = part.value
  })

  return {
    date: `${map.year}-${map.month}-${map.day}`,
    minutes: Number(map.hour) * 60 + Number(map.minute),
  }
}

export function isPricingSchemeAvailable(scheme, now = new Date()) {
  if (!scheme) return false

  const start = scheme.effectivity_start ? new Date(scheme.effectivity_start) : null
  const end = scheme.effectivity_end ? new Date(scheme.effectivity_end) : null

  const hasStart = !!start && !Number.isNaN(start.getTime())
  const hasEnd = !!end && !Number.isNaN(end.getTime())

  if (!hasStart && !hasEnd) return true

  if (hasStart && hasEnd) {
    const nowParts = getZonedParts(now)
    const startParts = getZonedParts(start)
    const endParts = getZonedParts(end)

    if (nowParts.date < startParts.date || nowParts.date > endParts.date) {
      return false
    }

    if (startParts.minutes <= endParts.minutes) {
      return nowParts.minutes >= startParts.minutes && nowParts.minutes <= endParts.minutes
    }

    return nowParts.minutes >= startParts.minutes || nowParts.minutes <= endParts.minutes
  }

  if (hasStart) return now.getTime() >= start.getTime()

  return now.getTime() <= end.getTime()
}
