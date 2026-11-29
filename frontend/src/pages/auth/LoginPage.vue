<script setup lang="ts">
import { ref, reactive } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Languages } from 'lucide-vue-next'
import BnInput from '@/components/ui/BnInput.vue'
import BnButton from '@/components/ui/BnButton.vue'
import BnCheckbox from '@/components/ui/BnCheckbox.vue'
import BnLogo from '@/components/shell/BnLogo.vue'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { ApiError } from '@/services/api'

const { t } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()
const router = useRouter()
const route = useRoute()

const form = reactive({ username: '', password: '', remember: false })
const errors = reactive<Record<string, string>>({})
const status = ref('')
const submitting = ref(false)
const showPassword = ref(false)

function validate() {
  errors.username = form.username.trim() ? '' : t('auth.required')
  errors.password = form.password ? '' : t('auth.required')
  return !errors.username && !errors.password
}

async function submit() {
  status.value = ''
  if (!validate()) return
  submitting.value = true
  try {
    const user = await auth.login(form.username.trim(), form.password, form.remember)
    if (user.locale && user.locale !== ui.locale) ui.locale = user.locale
    const redirect = typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/') ? route.query.redirect : '/'
    router.replace(redirect)
  } catch (e) {
    const err = e as ApiError
    Object.assign(errors, err.fieldErrors)
    status.value = err.message
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="flex min-h-screen items-center justify-center bg-slate-100 px-4 dark:bg-slate-950">
    <div class="w-full max-w-sm">
      <div class="rounded-2xl bg-white p-8 shadow-lg dark:bg-slate-900">
        <BnLogo class="mb-6 size-10" />
        <h1 class="text-2xl font-semibold">{{ $t('auth.title') }}</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ $t('auth.subtitle') }}</p>

        <form class="mt-6 space-y-4" novalidate @submit.prevent="submit">
          <BnInput v-model="form.username" :label="$t('auth.username')" autocomplete="username" :error="errors.username" ltr />
          <BnInput
            v-model="form.password"
            :label="$t('auth.password')"
            :type="showPassword ? 'text' : 'password'"
            autocomplete="current-password"
            :error="errors.password"
            ltr
          >
            <template #trailing>
              <button type="button" class="px-3 text-xs font-medium text-slate-500 hover:text-slate-900 dark:hover:text-slate-100" @click="showPassword = !showPassword">
                {{ showPassword ? $t('auth.hide') : $t('auth.show') }}
              </button>
            </template>
          </BnInput>
          <BnCheckbox v-model="form.remember" :label="$t('auth.remember')" />
          <BnButton type="submit" variant="primary" block :loading="submitting">
            {{ submitting ? $t('auth.submitting') : $t('auth.submit') }}
          </BnButton>
          <p v-if="status" class="text-center text-sm text-red-600" role="alert">{{ status }}</p>
        </form>
      </div>
      <div class="mt-4 flex items-center justify-between px-1 text-xs text-slate-500">
        <i18n-t keypath="auth.forgot" tag="span">
          <template #cmd><code class="font-mono" dir="ltr">bn:admin --reset</code></template>
        </i18n-t>
        <button type="button" class="flex items-center gap-1 hover:text-slate-900 dark:hover:text-slate-100" @click="ui.locale = ui.locale === 'en' ? 'fa' : 'en'">
          <Languages class="size-3.5" /> {{ ui.locale === 'en' ? 'فارسی' : 'English' }}
        </button>
      </div>
    </div>
  </div>
</template>
