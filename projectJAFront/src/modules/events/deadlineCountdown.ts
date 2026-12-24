import { dateTimeOnly } from '@/modules/events/dateUtils'

export type DeadlineParts = {
  expired: boolean
  months: number
  days: number
  hours: number
  minutes: number
  seconds: number
}

export type DeadlineUnitKey = 'months' | 'days' | 'hours' | 'minutes' | 'seconds'

export type DeadlineUnit = {
  key: DeadlineUnitKey
  value: number
  padded: string
}

/** Interpreta la fecha API; medianoche = fin de ese día (23:59:59). */
export function parseDeadlineMs(iso: string | null | undefined): number | null {
  if (!iso) return null
  const date = dateTimeOnly(iso)
  if (!date) return null
  if (date.getHours() === 0 && date.getMinutes() === 0 && date.getSeconds() === 0) {
    date.setHours(23, 59, 59, 999)
  }
  return date.getTime()
}

export function remainingDeadlineParts(endMs: number, nowMs: number): DeadlineParts {
  if (endMs <= nowMs) {
    return { expired: true, months: 0, days: 0, hours: 0, minutes: 0, seconds: 0 }
  }

  const end = new Date(endMs)
  const now = new Date(nowMs)
  let months = (end.getFullYear() - now.getFullYear()) * 12 + (end.getMonth() - now.getMonth())
  const afterMonths = new Date(now.getTime())
  afterMonths.setMonth(afterMonths.getMonth() + months)
  if (afterMonths.getTime() > endMs) {
    months -= 1
    afterMonths.setTime(now.getTime())
    afterMonths.setMonth(afterMonths.getMonth() + months)
  }
  if (months < 0) months = 0

  const remMs = Math.max(0, endMs - afterMonths.getTime())
  const totalSec = Math.floor(remMs / 1000)
  return {
    expired: false,
    months,
    days: Math.floor(totalSec / 86400),
    hours: Math.floor((totalSec % 86400) / 3600),
    minutes: Math.floor((totalSec % 3600) / 60),
    seconds: totalSec % 60,
  }
}

/** Oculta meses/días en 0 y las unidades mayores en 0 (horas → minutos → segundos). */
export function visibleDeadlineUnits(parts: DeadlineParts): DeadlineUnit[] {
  if (parts.expired) return []
  const chain: Array<{ key: DeadlineUnitKey; value: number; pad: boolean }> = []
  if (parts.months > 0) chain.push({ key: 'months', value: parts.months, pad: false })
  if (parts.days > 0) chain.push({ key: 'days', value: parts.days, pad: false })
  chain.push(
    { key: 'hours', value: parts.hours, pad: true },
    { key: 'minutes', value: parts.minutes, pad: true },
    { key: 'seconds', value: parts.seconds, pad: true },
  )

  let started = false
  const units: DeadlineUnit[] = []
  for (const unit of chain) {
    if (!started && unit.value === 0) continue
    started = true
    units.push({
      key: unit.key,
      value: unit.value,
      padded: unit.pad ? String(unit.value).padStart(2, '0') : String(unit.value),
    })
  }
  if (units.length === 0) {
    units.push({ key: 'seconds', value: 0, padded: '00' })
  }
  return units
}
