import { ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import {
  hasOmittedTutorial,
  omitTutorial,
  type TutorialKey,
} from '@/modules/tutorials/tutorialPreference'

export function useEventTutorial(key: TutorialKey) {
  const auth = useAuthStore()
  const visible = ref(false)
  const offered = ref(false)

  function maybeShow(): void {
    if (offered.value) return
    offered.value = true
    if (!hasOmittedTutorial(auth.user?.id, key)) {
      visible.value = true
    }
  }

  function close(): void {
    omitTutorial(auth.user?.id, key)
    visible.value = false
  }

  function open(): void {
    visible.value = true
  }

  return { visible, maybeShow, close, open }
}
