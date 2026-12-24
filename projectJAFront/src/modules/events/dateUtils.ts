/**
 * Utilidades de fecha calendario (sin corrimiento por zona horaria).
 * El API guarda fechas a medianoche UTC; hay que leer el Y-M-D del string.
 */

export function toApiDate(value: Date | null): string {
  if (!value) {
    const d = new Date()
    d.setDate(d.getDate() + 7)
    d.setHours(0, 0, 0, 0)
    value = d
  }
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${value.getFullYear()}-${pad(value.getMonth() + 1)}-${pad(value.getDate())} 00:00:00`
}

export function toApiDateOrEmpty(value: Date | null): string {
  if (!value) return ''
  return toApiDate(value)
}

/** Fecha y hora de pared, sin convertir de zona. El API la guarda tal cual. */
export function toApiDateTime(value: Date | null): string {
  const current = value ?? new Date()
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${current.getFullYear()}-${pad(current.getMonth() + 1)}-${pad(current.getDate())} ${pad(current.getHours())}:${pad(current.getMinutes())}:00`
}

/** Lee Y-M-D y hora del texto, sin correr el día por la zona horaria. */
export function dateTimeOnly(value: string | Date | null | undefined): Date | null {
  if (!value) return null
  if (value instanceof Date) {
    if (Number.isNaN(value.getTime())) return null
    return new Date(value.getFullYear(), value.getMonth(), value.getDate(), value.getHours(), value.getMinutes(), 0, 0)
  }
  const match = value.trim().match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/)
  if (!match) return null
  return new Date(
    Number(match[1]),
    Number(match[2]) - 1,
    Number(match[3]),
    Number(match[4] ?? 0),
    Number(match[5] ?? 0),
    0,
    0,
  )
}

export function formatDateTimeOnly(
  value: string | Date | null | undefined,
  locale = 'es-CO',
): string {
  const date = dateTimeOnly(value)
  if (!date) return '—'
  return date.toLocaleString(locale, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

/** Convierte ISO/API/Date a Date local a medianoche del día calendario. */
export function dateOnly(value: string | Date | null | undefined): Date | null {
  if (!value) return null

  if (typeof value === 'string') {
    const m = value.trim().match(/^(\d{4})-(\d{2})-(\d{2})/)
    if (m) {
      return new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), 0, 0, 0, 0)
    }
  }

  if (value instanceof Date) {
    if (Number.isNaN(value.getTime())) return null
    // DatePicker a veces entrega medianoche UTC del día elegido
    if (
      value.getUTCHours() === 0 &&
      value.getUTCMinutes() === 0 &&
      value.getUTCSeconds() === 0 &&
      value.getUTCMilliseconds() === 0
    ) {
      return new Date(value.getUTCFullYear(), value.getUTCMonth(), value.getUTCDate(), 0, 0, 0, 0)
    }
    return new Date(value.getFullYear(), value.getMonth(), value.getDate(), 0, 0, 0, 0)
  }

  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return null
  return new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0)
}

export function formatDateOnly(
  value: string | Date | null | undefined,
  locale = 'es-ES',
  options: Intl.DateTimeFormatOptions = {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
  },
): string {
  const d = dateOnly(value)
  if (!d) return '—'
  return d.toLocaleDateString(locale, options)
}

export function formatDateTime(
  value: string | Date | null | undefined,
  locale = 'es-ES',
): string {
  if (!value) return '—'
  const d = value instanceof Date ? value : new Date(value)
  if (Number.isNaN(d.getTime())) return '—'
  return d.toLocaleString(locale, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

export function addOneDay(from: Date): Date {
  const d = dateOnly(from) || new Date(from)
  d.setDate(d.getDate() + 1)
  return d
}

export function endOfCalendarDay(value: Date): Date {
  return new Date(value.getFullYear(), value.getMonth(), value.getDate(), 23, 59, 0, 0)
}

/** Si solo hay fecha (00:00), el cierre queda a las 23:59 de ese día. */
export function defaultEndDateTime(value: string | Date | null | undefined): Date | null {
  const dt = dateTimeOnly(value)
  if (!dt) return null
  if (dt.getHours() === 0 && dt.getMinutes() === 0) return endOfCalendarDay(dt)
  return dt
}

export function ensureEndAfterStart(start: Date, end: Date): Date {
  const startDay = dateOnly(start) || start
  const endDay = dateOnly(end) || end
  if (endDay.getTime() >= startDay.getTime()) return endDay
  return addOneDay(startDay)
}

export function ensureEndDateTimeAfterStart(start: Date, end: Date): Date {
  const current = dateTimeOnly(end) || end
  if (current.getTime() >= start.getTime()) return current
  const next = addOneDay(start)
  next.setHours(current.getHours(), current.getMinutes(), 0, 0)
  return next
}
