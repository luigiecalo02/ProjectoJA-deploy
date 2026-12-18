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

export function participationNodeStatus(node: ParticipationNode): ParticipationEvalStatus {
  if (nodeHasJudgeScore(node)) {
    if (
      node.puntaje_desde_hijos &&
      node.calificacion?.es_agregado &&
      node.calificacion.observaciones?.includes('Parcial')
    ) {
      return 'en_revision'
    }
    return 'calificada'
  }
  if (node.requiere_evidencia) {
    if ((node.evidencias?.length ?? 0) > 0) return 'en_revision'
    if (node.puntaje_desde_hijos) {
      const leaves = collectScoreableLeaves(node)
      if (leaves.length && leaves.every((n) => nodeHasJudgeScore(n))) return 'calificada'
      if (leaves.some((n) => nodeHasJudgeScore(n) || (n.evidencias?.length ?? 0) > 0)) {
        return 'en_revision'
      }
    }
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
