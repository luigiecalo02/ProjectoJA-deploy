export type TutorialKey = 'evidence' | 'enroll'

export function tutorialStorageKey(userId: number, key: TutorialKey): string {
  return `projectja_tutorial_omit_${key}_${userId}`
}

export function hasOmittedTutorial(userId: number | null | undefined, key: TutorialKey): boolean {
  if (!userId) return false
  return localStorage.getItem(tutorialStorageKey(userId, key)) === '1'
}

export function omitTutorial(userId: number | null | undefined, key: TutorialKey): void {
  if (!userId) return
  localStorage.setItem(tutorialStorageKey(userId, key), '1')
}
