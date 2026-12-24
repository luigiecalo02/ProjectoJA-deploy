import type { ParticipationNode } from '@/modules/events/types'

export type ParticipationEvalStatus =
  | 'calificada'
  | 'en_revision'
  | 'pendiente'
  | 'inscrito'
  | 'neutral'

export function nodeHasJudgeScore(node: ParticipationNode): boolean {
  const cal = node.calificacion
  if (!cal) return false
  if ((cal.jueces_count ?? 0) > 0) return true
  if (cal.es_promedio) return true
  if ((cal.aportes?.length ?? 0) > 0) return true
  if (cal.es_agregado) return true
  if (cal.tiempo_entrega || cal.puesto_entrega || cal.resultado_obtenido != null) return true
  return false
}

export function nodeHasSentEvidence(node: ParticipationNode): boolean {
  return (node.evidencias ?? []).some((item) => item.estado !== 'borrador')
}

export function nodeHasPendingReceipt(node: ParticipationNode): boolean {
  return (node.comprobantes ?? []).some((item) => item.estado === 'pendiente')
}

function collectScoreableLeaves(node: ParticipationNode): ParticipationNode[] {
  const out: ParticipationNode[] = []
  function walk(n: ParticipationNode) {
    if (n.es_calificable && !n.puntaje_desde_hijos) {
      out.push(n)
      return
    }
    for (const hijo of n.hijos || []) walk(hijo)
  }
  for (const hijo of node.hijos || []) walk(hijo)
  return out
}

export function nodeAwaitsJudgeScore(node: ParticipationNode): boolean {
  return (nodeHasSentEvidence(node) || nodeHasPendingReceipt(node)) && !nodeHasJudgeScore(node)
}

function nodeIsParent(node: ParticipationNode): boolean {
  return Boolean(node.puntaje_desde_hijos) || (node.hijos?.length ?? 0) > 0
}

export function participationNodeStatus(node: ParticipationNode): ParticipationEvalStatus {
  if (nodeIsParent(node)) {
    const leaves = collectScoreableLeaves(node)
    if (leaves.length && leaves.every((n) => nodeHasJudgeScore(n))) return 'calificada'
    return 'neutral'
  }
  if (nodeHasJudgeScore(node)) return 'calificada'
  if (nodeAwaitsJudgeScore(node)) return 'en_revision'
  if (node.requiere_evidencia || node.requiere_pago || node.precio != null) {
    if (node.requiere_inscripcion) {
      return node.inscrito ? 'inscrito' : 'pendiente'
    }
    return 'pendiente'
  }
  if (node.requiere_inscripcion) {
    return node.inscrito ? 'inscrito' : 'pendiente'
  }
  return 'neutral'
}
