<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Password from 'primevue/password'
import MultiSelect from 'primevue/multiselect'
import ToggleSwitch from 'primevue/toggleswitch'
import Checkbox from 'primevue/checkbox'
import MediaProfileUpload from '@/components/media/MediaProfileUpload.vue'
import Drawer from 'primevue/drawer'
import RadioButton from 'primevue/radiobutton'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import PageLoader from '@/components/PageLoader.vue'
import { usersService } from '@/services/usersService'
import { clubsService, personasService } from '@/services/clubsService'
import { organizacionesService } from '@/services/organizacionesService'
import { storageService } from '@/services/storageService'
import { getApiErrorMessage } from '@/services/api'
import { evaluatePasswordStrength, PASSWORD_MAX_LENGTH } from '@/utils/passwordStrength'
import { useAuthStore } from '@/stores/auth'
import { usePermission } from '@/composables/usePermission'
import { usePageChrome } from '@/composables/usePageChrome'
import type { User } from '@/modules/auth/types'
import type { RoleOption } from '@/modules/users/types'
import type { Club, ClubMinistry, ClubPersona, Persona } from '@/modules/clubs/types'
import type { Organizacion } from '@/modules/organizaciones/types'
import Select from 'primevue/select'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()
const { can } = usePermission()

const isProfile = computed(() => route.name === 'profile')
const isEdit = computed(() => route.name === 'users.edit' || isProfile.value)
const userId = computed(() => (isProfile.value ? Number(auth.user?.id) : Number(route.params.id)))
const accountHome = computed(() => (isProfile.value ? { name: 'dashboard' as const } : { name: 'users' as const }))

const loading = ref(false)
const saving = ref(false)
const editingUser = ref<User | null>(null)
const impersonating = ref(false)
const impersonateDialogVisible = ref(false)
const uploading = ref(false)
const roles = ref<RoleOption[]>([])
const clubs = ref<Club[]>([])
const personasSinUsuario = ref<Persona[]>([])
const organizaciones = ref<Organizacion[]>([])
const linkedPersona = ref<Persona | null>(null)
const personaMode = ref<'existing' | 'new'>('existing')

const idTipoOptions = [
  { label: 'CC', value: 'CC' },
  { label: 'TI', value: 'TI' },
  { label: 'CE', value: 'CE' },
  { label: 'PA', value: 'PA' },
]

const personaModeOptions = computed(() => [
  { label: t('users.personaModeExisting'), value: 'existing' as const },
  { label: t('users.personaModeNew'), value: 'new' as const },
])

const personaSelectOptions = computed(() =>
  personasSinUsuario.value.map((p) => ({
    id: p.id,
    label: [p.full_name || [p.nombre1, p.apellido1].filter(Boolean).join(' '), p.identificacion]
      .filter(Boolean)
      .join(' · '),
  })),
)

const orgSelectOptions = computed(() =>
  organizaciones.value.map((o) => ({
    id: o.id,
    label: o.tipo?.nombre ? `${o.nombre} (${o.tipo.nombre})` : o.nombre,
  })),
)

const needsPersonaLink = computed(() => !isEdit.value || !linkedPersona.value)

const clubDrawerOpen = ref(false)
const membersDrawerOpen = ref(false)
const savingClub = ref(false)
const loadingMembers = ref(false)
const membersClubName = ref('')
const members = ref<ClubPersona[]>([])

const roleOptions = computed(() =>
  roles.value
    .filter((role) => role.name !== 'super_admin')
    .map((role) => ({
      ...role,
      displayName: role.label || role.display_name || role.name,
    })),
)

const pastorRoleId = computed(() => roles.value.find((r) => r.name === 'pastor')?.id ?? null)

const hasPastorRole = computed(() => {
  const pastorId = pastorRoleId.value
  if (pastorId === null) return false
  return form.organizaciones.some((row) => row.rol_ids.includes(pastorId))
})

const clubOptions = computed(() =>
  clubs.value.map((club) => ({
    id: club.id,
    label: [club.nombre, club.distrito, club.ciudad].filter(Boolean).join(' · '),
  })),
)

const selectedClubs = computed(() =>
  clubs.value.filter((club) => form.club_ids.includes(club.id)),
)

const form = reactive({
  name: '',
  email: '',
  password: '',
  password_confirmation: '',
  changePassword: false,
  is_active: true,
  email_verified: false,
  club_ids: [] as number[],
  avatar_url: null as string | null,
  persona_id: null as number | null,
  organizaciones: [{ organizacion_id: null, rol_ids: [] }] as Array<{
    organizacion_id: number | null
    rol_ids: number[]
  }>,
  persona: {
    tipo_identificacion: 'CC',
    identificacion: '',
    nombre1: '',
    nombre2: '',
    apellido1: '',
    apellido2: '',
    telefono: '',
  },
})

const clubForm = reactive({
  nombre: '',
  distrito: '',
  ciudad: '',
  tipo: null as ClubMinistry | null,
  is_active: true,
})

const ministryOptions = computed(() => [
  { label: t('clubs.typeConquistadores'), value: 'conquistadores' as ClubMinistry },
  { label: t('clubs.typeAventureros'), value: 'aventureros' as ClubMinistry },
  { label: t('clubs.typeGuias'), value: 'guias_mayores' as ClubMinistry },
])

function ministryLabel(tipo: string): string {
  return ministryOptions.value.find((o) => o.value === tipo)?.label || tipo
}

const canLoginAs = computed(() => {
  const user = editingUser.value
  if (!isEdit.value || !user) return false
  if (auth.isImpersonating || !form.is_active || user.id === auth.user?.id) return false
  if (user.is_super && !auth.user?.is_super) return false
  return auth.canImpersonate || can('users.view') || can('users.update')
})

const pageTitle = computed(() => {
  if (isProfile.value) return t('nav.profile')
  return isEdit.value ? t('users.edit') : t('users.new')
})

usePageChrome(() => ({
  title: pageTitle.value,
  subtitle: isProfile.value ? t('users.profileSubtitle') : t('users.subtitle'),
  backTo: accountHome.value,
  actions: [
    {
      key: 'save',
      label: t('common.save'),
      icon: 'pi pi-save',
      loading: saving.value || uploading.value,
      onClick: () => void submit(),
    },
  ],
}))

watch(hasPastorRole, (enabled) => {
  if (!enabled) {
    form.club_ids = []
  }
})

function addOrganizacionRow(): void {
  form.organizaciones.push({ organizacion_id: null, rol_ids: [] })
}

function onChangePasswordToggle(enabled: boolean): void {
  if (!enabled) {
    form.password = ''
    form.password_confirmation = ''
  }
}

function removeOrganizacionRow(index: number): void {
  form.organizaciones.splice(index, 1)
  if (form.organizaciones.length === 0) {
    form.organizaciones.push({ organizacion_id: null, rol_ids: [] })
  }
}

function orgOptionsForRow(index: number) {
  const selectedElsewhere = new Set(
    form.organizaciones
      .map((row, i) => (i === index ? null : row.organizacion_id))
      .filter((id): id is number => id != null),
  )
  return orgSelectOptions.value.filter((o) => !selectedElsewhere.has(o.id))
}

const shouldValidatePassword = computed(
  () => !isEdit.value || form.changePassword,
)

const passwordStrength = computed(() => evaluatePasswordStrength(form.password))

const passwordLevelLabel = computed(() => {
  const labels = {
    mala: t('validation.passwordLevelMala'),
    facil: t('validation.passwordLevelFacil'),
    media: t('validation.passwordLevelMedia'),
    dificil: t('validation.passwordLevelDificil'),
  }
  return labels[passwordStrength.value.level]
})

async function confirmImpersonate(): Promise<void> {
  const user = editingUser.value
  if (!user || impersonating.value) return
  impersonating.value = true
  try {
    await auth.impersonate(user.id)
    impersonateDialogVisible.value = false
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('users.impersonateSuccess'),
      life: 2500,
    })
    await router.replace({ name: 'dashboard' })
  } catch (error) {
    impersonating.value = false
    showError(getApiErrorMessage(error))
  }
}

function showError(detail: string): void {
  toast.add({
    severity: 'error',
    summary: t('common.error'),
    detail,
    life: 4500,
  })
}

function validate(): string | null {
  if (!form.name.trim() || !form.email.trim()) {
    return t('validation.required')
  }
  if (shouldValidatePassword.value) {
    if (!form.password) {
      return t('validation.required')
    }
    if (!passwordStrength.value.canSave) {
      return t('validation.passwordIncomplete')
    }
    if (form.password !== form.password_confirmation) {
      return t('validation.passwordMatch')
    }
  }
  if (needsPersonaLink.value) {
    if (personaMode.value === 'existing' && !form.persona_id) {
      return t('users.personaRequired')
    }
    if (
      personaMode.value === 'new' &&
      (!form.persona.identificacion.trim() ||
        !form.persona.nombre1.trim() ||
        !form.persona.apellido1.trim())
    ) {
      return t('users.personaRequired')
    }
  }
  if (!isProfile.value) {
    for (const row of form.organizaciones) {
      if (!row.organizacion_id && row.rol_ids.length === 0) {
        continue
      }
      if (!row.organizacion_id || row.rol_ids.length === 0) {
        return t('users.organizacionRequired')
      }
    }
  }
  const orgIds = form.organizaciones
    .map((row) => row.organizacion_id)
    .filter((id): id is number => id != null)
  if (new Set(orgIds).size !== orgIds.length) {
    return t('users.organizacionDuplicate')
  }
  return null
}

async function loadRoles(): Promise<void> {
  roles.value = await usersService.roles()
}

async function loadClubs(): Promise<void> {
  clubs.value = await clubsService.availableForAccount(isEdit.value ? userId.value : null)
}

async function loadPersonasSinUsuario(): Promise<void> {
  const result = await personasService.list({ per_page: 100, sin_usuario: true })
  personasSinUsuario.value = result.items
}

async function loadOrganizaciones(): Promise<void> {
  const result = await organizacionesService.list({ per_page: 200 })
  organizaciones.value = result.items
}

async function loadUser(): Promise<void> {
  if (!isEdit.value) return
  loading.value = true
  try {
    const user = await usersService.get(userId.value)
    editingUser.value = user
    form.name = user.name
    form.email = user.email
    form.is_active = user.is_active
    form.email_verified = Boolean(user.email_verified)
    form.avatar_url = user.avatar_url
    form.club_ids = [...(user.club_ids || [])]
    linkedPersona.value = (user.persona as Persona | null | undefined) ?? null
    form.persona_id = user.persona_id ?? null
    form.organizaciones = (user.organizaciones || []).map((org) => ({
      organizacion_id: org.organizacion_id,
      rol_ids: (org.roles || []).map((r) => r.rol_id),
    }))
    if (form.organizaciones.length === 0) {
      form.organizaciones = [{ organizacion_id: null, rol_ids: [] }]
    }
  } catch (error) {
    showError(getApiErrorMessage(error))
  } finally {
    loading.value = false
  }
}

async function onAvatarSelect(file: File): Promise<void> {
  if (!file || !isEdit.value) return

  uploading.value = true
  try {
    const url = await storageService.uploadUserAvatar(userId.value, file)
    form.avatar_url = url
    if (auth.user && auth.user.id === userId.value) {
      auth.persistUser({ ...auth.user, avatar_url: url })
    }
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('users.avatarSuccess'),
      life: 2500,
    })
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    uploading.value = false
  }
}

function openClubDrawer(): void {
  clubForm.nombre = ''
  clubForm.distrito = ''
  clubForm.ciudad = ''
  clubForm.tipo = null
  clubForm.is_active = true
  clubDrawerOpen.value = true
}

async function createClubFromDrawer(): Promise<void> {
  if (!clubForm.nombre.trim()) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('validation.required'),
      life: 2500,
    })
    return
  }
  if (!clubForm.tipo) {
    toast.add({
      severity: 'warn',
      summary: t('common.error'),
      detail: t('clubs.typesRequired'),
      life: 2500,
    })
    return
  }

  savingClub.value = true
  try {
    const created = await clubsService.create({
      nombre: clubForm.nombre.trim(),
      distrito: clubForm.distrito.trim() || null,
      ciudad: clubForm.ciudad.trim() || null,
      tipos: [clubForm.tipo],
      is_active: clubForm.is_active,
    })
    clubs.value = [created, ...clubs.value.filter((c) => c.id !== created.id)]
    if (!form.club_ids.includes(created.id)) {
      form.club_ids.push(created.id)
    }
    clubDrawerOpen.value = false
    toast.add({
      severity: 'success',
      summary: t('common.success'),
      detail: t('clubs.createSuccess'),
      life: 2500,
    })
    await loadClubs()
    if (!form.club_ids.includes(created.id)) {
      form.club_ids.push(created.id)
    }
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    savingClub.value = false
  }
}

async function openMembersDrawer(club: Club): Promise<void> {
  membersDrawerOpen.value = true
  membersClubName.value = club.nombre
  loadingMembers.value = true
  members.value = []
  try {
    const detail = await clubsService.get(club.id)
    members.value = detail.personas || []
  } catch (error) {
    toast.add({
      severity: 'error',
      summary: t('common.error'),
      detail: getApiErrorMessage(error),
      life: 4000,
    })
  } finally {
    loadingMembers.value = false
  }
}

async function submit(): Promise<void> {
  const validationError = validate()
  if (validationError) {
    showError(validationError)
    return
  }

  saving.value = true
  try {
    const payload = isProfile.value
      ? {
          name: form.name.trim(),
          email: form.email.trim().toLowerCase(),
          ...(form.avatar_url ? { avatar_url: form.avatar_url } : {}),
          ...(shouldValidatePassword.value && form.password
            ? {
                password: form.password,
                password_confirmation: form.password_confirmation,
              }
            : {}),
        }
      : {
          name: form.name.trim(),
          email: form.email.trim().toLowerCase(),
          is_active: form.is_active,
          email_verified: form.email_verified,
          club_ids: hasPastorRole.value ? [...form.club_ids] : [],
          ...(form.avatar_url ? { avatar_url: form.avatar_url } : {}),
          ...(shouldValidatePassword.value && form.password
            ? {
                password: form.password,
                password_confirmation: form.password_confirmation,
              }
            : {}),
          ...(needsPersonaLink.value
            ? personaMode.value === 'existing'
              ? { persona_id: form.persona_id }
              : {
                  persona: {
                    tipo_identificacion: form.persona.tipo_identificacion,
                    identificacion: form.persona.identificacion.trim(),
                    nombre1: form.persona.nombre1.trim(),
                    nombre2: form.persona.nombre2.trim() || null,
                    apellido1: form.persona.apellido1.trim(),
                    apellido2: form.persona.apellido2.trim() || null,
                    telefono: form.persona.telefono.trim() || null,
                    correo: form.email.trim().toLowerCase(),
                  },
                }
            : {}),
          ...(form.organizaciones.some((row) => row.organizacion_id)
            ? {
                organizaciones: form.organizaciones
                  .filter((row) => row.organizacion_id)
                  .map((row) => ({
                    organizacion_id: row.organizacion_id as number,
                    rol_ids: [...row.rol_ids],
                  })),
              }
            : {}),
        }

    if (isEdit.value) {
      const updated = await usersService.update(userId.value, payload)
      if (isProfile.value && auth.user) {
        auth.persistUser({
          ...auth.user,
          name: updated.name,
          email: updated.email,
          avatar_url: updated.avatar_url ?? auth.user.avatar_url,
        })
      }
      toast.add({
        severity: 'success',
        summary: t('common.success'),
        detail: t('users.updateSuccess'),
        life: 2500,
      })
    } else {
      const created = await usersService.create(payload)
      toast.add({
        severity: 'success',
        summary: t('common.success'),
        detail: t('users.createSuccess'),
        life: 2500,
      })
      await router.replace({ name: 'users.edit', params: { id: created.id } })
      return
    }

    await router.push({ name: 'users' })
  } catch (error) {
    showError(getApiErrorMessage(error))
  } finally {
    saving.value = false
  }
}

onMounted(async () => {
  try {
    if (!isProfile.value) {
      await Promise.all([loadRoles(), loadClubs(), loadPersonasSinUsuario(), loadOrganizaciones()])
    }
    await loadUser()
  } catch (error) {
    showError(getApiErrorMessage(error))
  }
})
</script>

<template>
  <section class="pj-page">
    <header class="pj-page__header">
      <div>
        <h1 class="pj-page__title">{{ pageTitle }}</h1>
        <p class="pj-page__subtitle">{{ isProfile ? t('users.profileSubtitle') : t('users.subtitle') }}</p>
      </div>
      <Button :label="t('common.back')" text @click="router.push(accountHome)" />
    </header>

    <form class="pj-panel user-form" @submit.prevent="submit">
      <PageLoader v-if="loading" :label="t('common.loading')" />

      <div v-else class="user-form-layout">
        <aside class="user-form-layout__photo">
          <MediaProfileUpload
            compact
            dense
            :src="form.avatar_url"
            :busy="uploading"
            :disabled="!isEdit"
            :hint="isEdit ? undefined : `${t('users.uploadAvatar')} — ${t('common.save')}`"
            @select="onAvatarSelect"
          />
          <small v-if="!isEdit" class="pj-muted photo-hint">
            {{ t('users.uploadAvatar') }} — {{ t('common.save') }}
          </small>
        </aside>

        <div class="user-form-layout__account">
          <div class="account-fields">
            <div class="pj-field">
              <label for="name">{{ t('users.name') }}</label>
              <InputText id="name" v-model="form.name" required fluid />
            </div>

            <div class="pj-field">
              <label for="email">{{ t('users.email') }}</label>
              <InputText id="email" v-model="form.email" type="email" required fluid />
            </div>

            <div v-if="shouldValidatePassword" class="pj-field password-field">
              <label for="password">{{ t('users.password') }}</label>
              <Password
                id="password"
                v-model="form.password"
                :feedback="false"
                toggle-mask
                fluid
                autocomplete="new-password"
                :maxlength="PASSWORD_MAX_LENGTH"
              />
            </div>

            <div v-if="shouldValidatePassword" class="pj-field password-field">
              <label for="password_confirmation">{{ t('users.passwordConfirm') }}</label>
              <Password
                id="password_confirmation"
                v-model="form.password_confirmation"
                :feedback="false"
                toggle-mask
                fluid
                autocomplete="new-password"
                :maxlength="PASSWORD_MAX_LENGTH"
              />
              <small
                v-if="form.password_confirmation"
                class="password-match"
                :class="{ ok: form.password === form.password_confirmation }"
              >
                {{
                  form.password === form.password_confirmation
                    ? t('validation.passwordRuleMatch')
                    : t('validation.passwordMatch')
                }}
              </small>
            </div>

            <div v-if="!isProfile" class="pj-field">
              <label>{{ t('users.status') }}</label>
              <div class="status-row">
                <ToggleSwitch v-model="form.is_active" />
                <span>{{ form.is_active ? t('common.active') : t('common.inactive') }}</span>
              </div>
            </div>

            <div v-if="!isProfile" class="pj-field">
              <label>{{ t('users.emailVerified') }}</label>
              <div class="status-row">
                <ToggleSwitch v-model="form.email_verified" />
                <span>{{ form.email_verified ? t('users.emailVerifiedOn') : t('users.emailVerifiedOff') }}</span>
              </div>
              <small class="pj-muted">{{ t('users.emailVerifiedHint') }}</small>
            </div>

            <div v-if="isEdit" class="pj-field">
              <div class="password-toggle">
                <Checkbox
                  v-model="form.changePassword"
                  input-id="change_password"
                  binary
                  @update:model-value="onChangePasswordToggle"
                />
                <label for="change_password">{{ t('users.changePassword') }}</label>
              </div>
              <small class="pj-muted">{{ t('users.changePasswordHint') }}</small>
            </div>

            <div v-if="shouldValidatePassword" class="password-strength account-fields__full" aria-live="polite">
              <div class="password-strength__track">
                <span
                  class="password-strength__fill"
                  :class="`is-${passwordStrength.level}`"
                />
              </div>
              <div class="password-strength__meta">
                <strong :class="`is-${passwordStrength.level}`">{{ passwordLevelLabel }}</strong>
                <small>{{ t('validation.passwordStrong') }}</small>
              </div>
            </div>
          </div>
        </div>

        <div v-if="!isProfile" class="user-form-layout__persona persona-block">
          <h3 class="persona-block__title">{{ t('users.personaSection') }}</h3>
          <p class="pj-muted persona-block__hint">{{ t('users.personaHint') }}</p>

          <div v-if="linkedPersona" class="persona-linked">
            <strong>{{ t('users.personaLinked') }}:</strong>
            <span>
              {{ linkedPersona.full_name || [linkedPersona.nombre1, linkedPersona.apellido1].filter(Boolean).join(' ') }}
              · {{ linkedPersona.tipo_identificacion }} {{ linkedPersona.identificacion }}
            </span>
          </div>

          <template v-else>
            <div class="pj-field">
              <Select
                v-model="personaMode"
                :options="personaModeOptions"
                option-label="label"
                option-value="value"
                fluid
              />
            </div>

            <div v-if="personaMode === 'existing'" class="pj-field">
              <label for="persona_id">{{ t('users.personaSelect') }}</label>
              <Select
                id="persona_id"
                v-model="form.persona_id"
                :options="personaSelectOptions"
                option-label="label"
                option-value="id"
                filter
                show-clear
                fluid
                :placeholder="t('users.personaSelectPlaceholder')"
              />
            </div>

            <div v-else class="persona-new-grid">
              <div class="pj-field">
                <label>{{ t('users.personaTipoId') }}</label>
                <Select
                  v-model="form.persona.tipo_identificacion"
                  :options="idTipoOptions"
                  option-label="label"
                  option-value="value"
                  fluid
                />
              </div>
              <div class="pj-field">
                <label>{{ t('users.personaIdentificacion') }}</label>
                <InputText v-model="form.persona.identificacion" fluid />
              </div>
              <div class="pj-field">
                <label>{{ t('users.personaNombre1') }}</label>
                <InputText v-model="form.persona.nombre1" fluid />
              </div>
              <div class="pj-field">
                <label>{{ t('users.personaNombre2') }}</label>
                <InputText v-model="form.persona.nombre2" fluid />
              </div>
              <div class="pj-field">
                <label>{{ t('users.personaApellido1') }}</label>
                <InputText v-model="form.persona.apellido1" fluid />
              </div>
              <div class="pj-field">
                <label>{{ t('users.personaApellido2') }}</label>
                <InputText v-model="form.persona.apellido2" fluid />
              </div>
              <div class="pj-field">
                <label>{{ t('users.personaTelefono') }}</label>
                <InputText v-model="form.persona.telefono" fluid />
              </div>
            </div>
          </template>
        </div>

        <div v-if="!isProfile" class="user-form-layout__orgs persona-block">
          <div class="org-block__header">
            <div>
              <h3 class="persona-block__title">{{ t('users.organizacionSection') }}</h3>
              <p class="pj-muted persona-block__hint">{{ t('users.organizacionHint') }}</p>
            </div>
            <Button
              type="button"
              :label="t('users.organizacionAdd')"
              icon="pi pi-plus"
              size="small"
              outlined
              @click="addOrganizacionRow"
            />
          </div>

          <div
            v-for="(row, index) in form.organizaciones"
            :key="index"
            class="org-row"
          >
            <div class="pj-field">
              <label :for="`organizacion_id_${index}`">{{ t('users.organizacion') }}</label>
              <Select
                :id="`organizacion_id_${index}`"
                v-model="row.organizacion_id"
                :options="orgOptionsForRow(index)"
                option-label="label"
                option-value="id"
                filter
                show-clear
                fluid
                :placeholder="t('users.organizacionPlaceholder')"
                @update:model-value="row.rol_ids = []"
              />
            </div>
            <div class="pj-field">
              <label :for="`organizacion_rol_ids_${index}`">{{ t('users.organizacionRoles') }}</label>
              <MultiSelect
                :id="`organizacion_rol_ids_${index}`"
                v-model="row.rol_ids"
                :options="roleOptions"
                option-label="displayName"
                option-value="id"
                filter
                display="chip"
                fluid
                :disabled="!row.organizacion_id"
                :placeholder="t('users.organizacionRolesPlaceholder')"
              />
            </div>
            <Button
              type="button"
              icon="pi pi-trash"
              severity="danger"
              text
              rounded
              :aria-label="t('common.delete')"
              :disabled="form.organizaciones.length === 1 && !row.organizacion_id"
              @click="removeOrganizacionRow(index)"
            />
          </div>
        </div>

        <div v-if="hasPastorRole" class="user-form-layout__clubs clubs-block">
          <div class="clubs-block__head">
            <label for="clubs">{{ t('users.associatedClubs') }}</label>
            <Button
              v-if="can('clubs.create')"
              type="button"
              icon="pi pi-plus"
              size="small"
              :label="t('users.newClubDrawer')"
              text
              @click="openClubDrawer"
            />
          </div>
          <MultiSelect
            id="clubs"
            v-model="form.club_ids"
            :options="clubOptions"
            option-label="label"
            option-value="id"
            display="chip"
            filter
            fluid
            :placeholder="t('users.clubsPlaceholder')"
          />
          <small class="pj-muted">{{ t('users.clubsHint') }} {{ t('users.clubsExclusive') }}</small>

          <div v-if="selectedClubs.length" class="selected-clubs">
            <article v-for="club in selectedClubs" :key="club.id" class="selected-club">
              <div class="selected-club__info">
                <img v-if="club.logo_url" :src="club.logo_url" :alt="club.nombre" class="selected-club__logo" />
                <div>
                  <strong>{{ club.nombre }}</strong>
                  <span class="pj-muted">{{ [club.distrito, club.ciudad].filter(Boolean).join(' · ') || '—' }}</span>
                  <span v-if="club.tipos?.[0]" class="pj-muted">
                    {{ ministryLabel(club.tipos[0]) }}
                  </span>
                </div>
              </div>
              <Button
                type="button"
                icon="pi pi-users"
                size="small"
                text
                :label="t('users.viewMembers')"
                @click="openMembersDrawer(club)"
              />
            </article>
          </div>
        </div>

        <div class="user-form-layout__actions form-actions">
          <Button
            v-if="canLoginAs"
            type="button"
            class="form-actions__autologin"
            outlined
            icon="pi pi-sign-in"
            :label="t('users.impersonate')"
            :disabled="saving || uploading || impersonating"
            @click="impersonateDialogVisible = true"
          />
          <Button type="button" :label="t('common.cancel')" text @click="router.push(accountHome)" />
          <Button type="submit" :label="t('common.save')" :loading="saving || uploading" />
        </div>
      </div>
    </form>

    <Drawer
      v-model:visible="clubDrawerOpen"
      position="right"
      class="wide-drawer"
      :header="t('users.newClubDrawer')"
      :style="{ width: '90vw', maxWidth: '90vw' }"
    >
      <div class="drawer-form">
        <p class="pj-muted">{{ t('users.newClubDrawerHint') }}</p>
        <div class="pj-field">
          <label for="club_nombre">{{ t('clubs.name') }}</label>
          <InputText id="club_nombre" v-model="clubForm.nombre" fluid required />
        </div>
        <div class="drawer-grid">
          <div class="pj-field">
            <label for="club_distrito">{{ t('clubs.district') }}</label>
            <InputText id="club_distrito" v-model="clubForm.distrito" fluid />
          </div>
          <div class="pj-field">
            <label for="club_ciudad">{{ t('clubs.city') }}</label>
            <InputText id="club_ciudad" v-model="clubForm.ciudad" fluid />
          </div>
        </div>
        <div class="pj-field">
          <label>{{ t('clubs.types') }}</label>
          <div class="types-row">
            <label v-for="opt in ministryOptions" :key="opt.value" class="type-check">
              <RadioButton v-model="clubForm.tipo" :input-id="`drawer-tipo-${opt.value}`" :value="opt.value" />
              <span>{{ opt.label }}</span>
            </label>
          </div>
          <small class="pj-muted">{{ t('clubs.typesHint') }}</small>
        </div>
        <div class="status-row">
          <ToggleSwitch v-model="clubForm.is_active" />
          <span>{{ clubForm.is_active ? t('common.active') : t('common.inactive') }}</span>
        </div>
        <div class="form-actions">
          <Button type="button" :label="t('common.cancel')" text @click="clubDrawerOpen = false" />
          <Button type="button" :label="t('common.create')" :loading="savingClub" @click="createClubFromDrawer" />
        </div>
      </div>
    </Drawer>

    <Drawer
      v-model:visible="membersDrawerOpen"
      position="right"
      class="wide-drawer members-drawer"
      :header="`${t('users.clubMembers')}: ${membersClubName}`"
      :style="{ width: '90vw', maxWidth: '90vw' }"
    >
      <PageLoader v-if="loadingMembers" :label="t('common.loading')" />
      <DataTable v-else :value="members" data-key="id" striped-rows size="small">
        <template #empty>
          <p class="pj-muted">{{ t('users.noMembers') }}</p>
        </template>
        <Column field="full_name" :header="t('personas.firstName')" />
        <Column :header="t('personas.idNumber')">
          <template #body="{ data }">
            {{ data.tipo_identificacion }} {{ data.identificacion }}
          </template>
        </Column>
        <Column field="correo" :header="t('personas.email')" />
        <Column field="telefono" :header="t('personas.phone')" />
      </DataTable>
    </Drawer>

    <Dialog
      v-model:visible="impersonateDialogVisible"
      modal
      :header="t('users.impersonate')"
      :style="{ width: 'min(92vw, 460px)' }"
      :closable="!impersonating"
    >
      <p>{{ t('users.impersonateConfirm', { name: editingUser?.name || form.name }) }}</p>
      <template #footer>
        <Button
          :label="t('common.cancel')"
          text
          :disabled="impersonating"
          @click="impersonateDialogVisible = false"
        />
        <Button
          :label="t('users.impersonate')"
          icon="pi pi-sign-in"
          :loading="impersonating"
          @click="confirmImpersonate"
        />
      </template>
    </Dialog>
  </section>
</template>

<style scoped>
.avatar-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 1rem;
}

.avatar-placeholder {
  display: grid;
  place-items: center;
  font-family: var(--pj-font-display);
  font-weight: 700;
  font-size: 1.5rem;
  color: var(--pj-text-muted);
}

.status-row {
  display: flex;
  align-items: center;
  gap: 0.65rem;
  min-height: 2.5rem;
}

.user-form {
  overflow-x: clip;
}

.user-form-layout {
  display: grid;
  gap: 1rem;
}

.user-form-layout__photo,
.user-form-layout__account,
.user-form-layout .pj-field {
  min-width: 0;
}

.photo-hint {
  display: block;
  margin-top: 0.45rem;
  text-align: center;
}

.account-fields {
  display: grid;
  gap: 0.75rem;
}

.user-form-layout__photo :deep(.media-card) {
  padding: 0.7rem;
  border-radius: 12px;
}

.user-form-layout__photo :deep(.media-card__head),
.user-form-layout__photo :deep(.media-card__meta),
.user-form-layout__photo :deep(.media-card__hint) {
  display: none;
}

.user-form-layout__photo :deep(.p-button) {
  width: 100%;
}

@media (min-width: 900px) {
  .user-form-layout {
    grid-template-columns: 13.5rem minmax(0, 1fr);
    align-items: start;
  }

  .user-form-layout__photo {
    grid-column: 1;
    grid-row: 1;
  }

  .user-form-layout__account {
    grid-column: 2;
    grid-row: 1;
  }

  .user-form-layout__persona,
  .user-form-layout__orgs,
  .user-form-layout__clubs,
  .user-form-layout__actions {
    grid-column: 1 / -1;
  }

  .account-fields {
    grid-template-columns: 1fr 1fr;
  }

  .account-fields__full {
    grid-column: 1 / -1;
  }
}

.password-field :deep(.p-password) {
  display: flex;
  width: 100%;
  max-width: 100%;
}

.password-field :deep(.p-password-input) {
  flex: 1 1 auto;
}

.password-field :deep(.p-password-input),
.user-form :deep(.p-select),
.user-form :deep(.p-multiselect),
.user-form :deep(.p-inputtext) {
  width: 100%;
  max-width: 100%;
  min-width: 0;
}

.user-form :deep(.p-select-label),
.user-form :deep(.p-multiselect-label-container),
.user-form :deep(.p-multiselect-label) {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
}

.password-match {
  font-size: 0.78rem;
  color: var(--pj-danger);
}

.password-match.ok {
  color: #15803d;
}

.password-strength {
  display: grid;
  gap: 0.35rem;
}

.password-strength__track {
  height: 0.4rem;
  border-radius: 999px;
  background: color-mix(in srgb, var(--pj-border) 70%, transparent);
  overflow: hidden;
}

.password-strength__fill {
  display: block;
  height: 100%;
  border-radius: inherit;
  transition: width 0.2s ease, background-color 0.2s ease;
}

.password-strength__fill.is-mala {
  width: 25%;
  background: #dc2626;
}

.password-strength__fill.is-facil {
  width: 50%;
  background: #ea580c;
}

.password-strength__fill.is-media {
  width: 75%;
  background: #ca8a04;
}

.password-strength__fill.is-dificil {
  width: 100%;
  background: #15803d;
}

.password-strength__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.35rem 0.75rem;
}

.password-strength__meta strong {
  font-size: 0.82rem;
}

.password-strength__meta strong.is-mala { color: #dc2626; }
.password-strength__meta strong.is-facil { color: #ea580c; }
.password-strength__meta strong.is-media { color: #ca8a04; }
.password-strength__meta strong.is-dificil { color: #15803d; }

.password-strength__meta small {
  color: var(--pj-text-muted);
}

.password-toggle {
  display: flex;
  align-items: center;
  gap: 0.55rem;
}

.password-toggle label {
  margin: 0;
  cursor: pointer;
}

.form-actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
  margin-top: 0.5rem;
}

.form-actions__autologin {
  margin-right: auto;
}

.clubs-block__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}

.selected-clubs {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  margin-top: 0.65rem;
}

.selected-club {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.55rem 0.7rem;
  border-radius: 8px;
  border: 1px solid color-mix(in srgb, var(--pj-navy) 12%, transparent);
  background: color-mix(in srgb, var(--pj-navy) 3%, transparent);
}

.selected-club__info {
  display: flex;
  align-items: center;
  gap: 0.65rem;
  min-width: 0;
}

.selected-club__info > div {
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
  min-width: 0;
}

.selected-club__logo {
  width: 2.25rem;
  height: 2.25rem;
  border-radius: 6px;
  object-fit: cover;
}

.drawer-form {
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
  padding-bottom: 1rem;
}

.drawer-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
}

.types-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.85rem;
}

.type-check {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  cursor: pointer;
}

@media (max-width: 640px) {
  .drawer-grid {
    grid-template-columns: 1fr;
  }

  .selected-club {
    flex-direction: column;
    align-items: stretch;
  }
}

.persona-block {
  border: 1px solid color-mix(in srgb, var(--pj-border) 70%, transparent);
  border-radius: 12px;
  padding: 0.85rem 1rem;
  background: color-mix(in srgb, var(--pj-navy) 3%, transparent);
}

.persona-block__title {
  margin: 0 0 0.25rem;
  font-size: 1rem;
  color: var(--pj-navy);
}

.persona-block__hint {
  margin: 0 0 0.75rem;
  font-size: 0.85rem;
}

.org-block__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.75rem;
}

.org-block__header .persona-block__hint {
  margin-bottom: 0;
}

.org-row {
  display: grid;
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 1.4fr) auto;
  gap: 0.75rem;
  align-items: end;
  margin-bottom: 0.75rem;
}

@media (max-width: 900px) {
  .org-row {
    grid-template-columns: 1fr;
  }

  .org-block__header {
    flex-direction: column;
    align-items: stretch;
  }

  .org-block__header .p-button {
    width: 100%;
  }

  .form-actions {
    flex-direction: column-reverse;
    align-items: stretch;
  }

  .form-actions__autologin {
    margin-right: 0;
  }

  .clubs-block__head {
    flex-direction: column;
    align-items: stretch;
  }
}

.persona-linked {
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem 0.55rem;
  font-size: 0.92rem;
}

.persona-new-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.75rem;
}

@media (max-width: 720px) {
  .persona-new-grid {
    grid-template-columns: 1fr;
  }

  .persona-block {
    padding: 0.7rem 0.75rem;
  }
}
</style>

<style>
.wide-drawer.p-drawer {
  width: 90vw !important;
  max-width: 90vw !important;
}

.members-drawer.p-drawer {
  z-index: 1201;
}
</style>
