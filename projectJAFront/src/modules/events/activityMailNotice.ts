export type ActivityMailNotice = {
  rol: string
  email: string
  enviado: boolean
  motivo?: string | null
}

export function activityMailNoticeText(items?: ActivityMailNotice[] | null): string {
  const notices = items ?? []
  if (!notices.length) {
    return 'No hay correos de notificación para enviar.'
  }

  const sent = notices.filter((item) => item.enviado).map((item) => item.email)
  const failed = notices.filter((item) => !item.enviado)

  if (sent.length && !failed.length) {
    return `Notificación enviada a: ${sent.join(', ')}.`
  }
  if (sent.length) {
    return `Notificación enviada a: ${sent.join(', ')}. No se pudo enviar a: ${failed
      .map((item) => item.email)
      .join(', ')}.`
  }

  const emails = notices.map((item) => item.email).join(', ')
  const motivo = failed[0]?.motivo
  return motivo
    ? `No se envió la notificación a ${emails}. ${motivo}`
    : `No se envió la notificación a ${emails}.`
}
