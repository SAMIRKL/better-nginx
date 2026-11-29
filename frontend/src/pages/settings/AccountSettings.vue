<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BnCard from '@/components/ui/BnCard.vue'
import BnInput from '@/components/ui/BnInput.vue'
import BnButton from '@/components/ui/BnButton.vue'
import { api, ApiError } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toast'
import type { User } from '@/types/api'

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToastStore()

const profile = reactive({ name: auth.user?.name ?? '', email: auth.user?.email ?? '' })
const profileErrors = reactive<Record<string, string>>({})
const savingProfile = ref(false)

const pw = reactive({ current_password: '', password: '', password_confirmation: '' })
const pwErrors = reactive<Record<string, string>>({})
const savingPw = ref(false)

async function saveProfile() {
  savingProfile.value = true
  Object.keys(profileErrors).forEach((k) => delete profileErrors[k])
  try {
    auth.user = await api.put<User>('/auth/profile', { name: profile.name, email: profile.email || null })
    toast.success(t('settings.profileSaved'))
  } catch (e) {
    Object.assign(profileErrors, (e as ApiError).fieldErrors)
    toast.error(t('common.somethingWrong'), (e as ApiError).message)
  } finally {
    savingProfile.value = false
  }
}

async function changePassword() {
  Object.keys(pwErrors).forEach((k) => delete pwErrors[k])
  if (pw.password.length < 10) pwErrors.password = t('settings.minLength', { n: 10 })
  if (pw.password !== pw.password_confirmation) pwErrors.password_confirmation = t('settings.passwordsDontMatch')
  if (!pw.current_password) pwErrors.current_password = t('auth.required')
  if (Object.values(pwErrors).some(Boolean)) return

  savingPw.value = true
  try {
    await api.put('/auth/password', { ...pw })
    toast.success(t('settings.passwordChanged'))
    pw.current_password = pw.password = pw.password_confirmation = ''
  } catch (e) {
    Object.assign(pwErrors, (e as ApiError).fieldErrors)
    if (!Object.keys((e as ApiError).fieldErrors).length) toast.error(t('common.somethingWrong'), (e as ApiError).message)
  } finally {
    savingPw.value = false
  }
}
</script>

<template>
  <div class="grid gap-6 lg:grid-cols-2">
    <BnCard :title="$t('settings.profile')" :subtitle="$t('settings.profileHelp')">
      <form class="space-y-4" novalidate @submit.prevent="saveProfile">
        <BnInput :model-value="auth.user?.username" :label="$t('auth.username')" disabled ltr />
        <BnInput v-model="profile.name" :label="$t('settings.displayName')" :error="profileErrors.name" />
        <BnInput v-model="profile.email" type="email" :label="$t('settings.email')" :error="profileErrors.email" ltr />
        <p class="text-xs text-slate-500">
          {{ $t('settings.lastLogin') }}:
          <span dir="ltr">{{ auth.user?.last_login_at ? new Date(auth.user.last_login_at).toLocaleString() : $t('common.never') }} · {{ auth.user?.last_login_ip }}</span>
        </p>
        <BnButton type="submit" variant="primary" :loading="savingProfile">{{ savingProfile ? $t('common.saving') : $t('common.save') }}</BnButton>
      </form>
    </BnCard>

    <BnCard :title="$t('settings.password')" :subtitle="$t('settings.passwordHelp')">
      <form class="space-y-4" novalidate @submit.prevent="changePassword">
        <BnInput v-model="pw.current_password" type="password" :label="$t('settings.currentPassword')" autocomplete="current-password" :error="pwErrors.current_password" ltr />
        <BnInput v-model="pw.password" type="password" :label="$t('settings.newPassword')" autocomplete="new-password" :error="pwErrors.password" ltr />
        <BnInput v-model="pw.password_confirmation" type="password" :label="$t('settings.confirmPassword')" autocomplete="new-password" :error="pwErrors.password_confirmation" ltr />
        <BnButton type="submit" variant="primary" :loading="savingPw">{{ $t('settings.changePassword') }}</BnButton>
      </form>
    </BnCard>
  </div>
</template>
