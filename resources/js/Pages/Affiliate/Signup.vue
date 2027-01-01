<template>
  <GuestLayout>
    <Head :title="t('Become an Affiliate')" />

    <div class="min-h-screen bg-gray-50 py-12">
      <div class="mx-auto max-w-2xl px-4 sm:px-6 lg:px-8">
        <div class="rounded-xl bg-white p-8 border border-line">
          <div class="text-center">
            <h1 class="text-2xl font-bold text-gray-900">{{ existingCustomer ? 'Apply to the Affiliate Program' : 'Create an Affiliate Account' }}</h1>
            <p class="mt-2 text-sm leading-6 text-gray-600">
              {{ t('Applications begin as pending and are reviewed before program access. Commission eligibility follows the terms assigned to an affiliate account.') }}
            </p>
          </div>

          <form @submit.prevent="submit" class="mt-8 space-y-6">
            <div v-if="existingCustomer" class="rounded-md border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
              <p class="font-semibold">{{ t('Using your existing customer account') }}</p>
              <p class="mt-2">{{ existingCustomer.name }}</p>
              <p>{{ existingCustomer.email }}</p>
              <p class="mt-2 text-xs text-slate-500">{{ t('No additional customer account will be created.') }}</p>
            </div>

            <template v-if="!existingCustomer">
            <div>
              <InputLabel for="name" value="Full Name" />
              <TextInput
                id="name"
                v-model="form.name"
                type="text"
                class="mt-1 block w-full"
                :placeholder="t('Your full name')"
                required
              />
              <InputError :message="form.errors.name" class="mt-2" />
            </div>

            <div>
              <InputLabel for="email" value="Email Address" />
              <TextInput
                id="email"
                v-model="form.email"
                type="email"
                class="mt-1 block w-full"
                :placeholder="t('you@example.com')"
                required
              />
              <InputError :message="form.errors.email" class="mt-2" />
            </div>

            <div>
              <InputLabel for="password" value="Password" />
              <TextInput
                id="password"
                v-model="form.password"
                type="password"
                class="mt-1 block w-full"
                :placeholder="t('Min. 8 characters')"
                required
              />
              <InputError :message="form.errors.password" class="mt-2" />
            </div>

            <div>
              <InputLabel for="password_confirmation" value="Confirm Password" />
              <TextInput
                id="password_confirmation"
                v-model="form.password_confirmation"
                type="password"
                class="mt-1 block w-full"
                :placeholder="t('Repeat password')"
                required
              />
            </div>
            </template>

            <template v-if="existingCustomer && requiresPortalPassword">
              <div>
                <InputLabel for="password" value="Affiliate portal password" />
                <TextInput id="password" v-model="form.password" type="password" class="mt-1 block w-full" required />
                <InputError :message="form.errors.password" class="mt-2" />
              </div>
              <div>
                <InputLabel for="password_confirmation" value="Confirm password" />
                <TextInput id="password_confirmation" v-model="form.password_confirmation" type="password" class="mt-1 block w-full" required />
              </div>
            </template>

            <div class="flex items-center gap-2">
              <Checkbox id="agree_terms" v-model:checked="form.agree_terms" />
              <label for="agree_terms" class="text-sm text-gray-600">
                I agree to the
                <Link href="/legal/terms-of-service" class="text-accent-ink hover:underline">{{ t('Terms of Service') }}</Link>
                and
                <Link href="/legal/privacy-policy" class="text-accent-ink hover:underline">{{ t('Privacy Policy') }}</Link>
              </label>
            </div>
            <InputError :message="form.errors.agree_terms" class="mt-2" />

            <PrimaryButton :disabled="form.processing" class="w-full justify-center">
              {{ form.processing ? 'Submitting...' : (existingCustomer ? 'Submit Application' : 'Create Affiliate Account') }}
            </PrimaryButton>
          </form>

          <p class="mt-6 text-center text-sm text-gray-500">
            Already have an account?
            <a :href="affiliateLoginUrl" class="font-medium text-accent-ink hover:underline">{{ t('Sign in') }}</a>
          </p>
        </div>
      </div>
    </div>
  </GuestLayout>
</template>

<script setup>
import { useTranslations } from '@/i18n'

const { t } = useTranslations()
import { useForm, Head, Link } from '@inertiajs/vue3'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import InputLabel from '@/Components/InputLabel.vue'
import TextInput from '@/Components/TextInput.vue'
import InputError from '@/Components/InputError.vue'
import Checkbox from '@/Components/Checkbox.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'

const props = defineProps({
  existingCustomer: { type: Object, default: null },
  requiresPortalPassword: { type: Boolean, default: false },
  affiliateLoginUrl: { type: String, required: true },
})

const form = useForm({
  name: props.existingCustomer?.name ?? '',
  email: props.existingCustomer?.email ?? '',
  password: '',
  password_confirmation: '',
  agree_terms: false,
})

function submit() {
  form.post(route(props.existingCustomer ? 'affiliate.apply.store' : 'affiliate.signup.store'), {
    onError: () => form.reset('password', 'password_confirmation'),
  })
}
</script>
