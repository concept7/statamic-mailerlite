<template>
  <div class="max-w-3xl mx-auto py-6 px-4">
    <header class="mb-6">
      <h1 class="text-2xl font-semibold tracking-tight text-gray-900 dark:text-gray-100">
        {{ __('MailerLite Settings') }}
      </h1>
      <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
        {{ __('Configure your MailerLite API key. The key is stored encrypted at rest.') }}
      </p>
    </header>

    <form
      class="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-lg shadow p-6"
      @submit.prevent="onSave"
      novalidate
    >
      <div class="space-y-2">
        <label
          for="mailerlite-api-key"
          class="block text-sm font-medium text-gray-900 dark:text-gray-100"
        >
          {{ __('API Key') }}
          <span v-if="hasApiKey" class="ml-2 text-xs font-normal text-gray-500 dark:text-gray-400">
            ({{ __('A key is currently saved — entering a new value replaces it.') }})
          </span>
        </label>
        <input
          id="mailerlite-api-key"
          v-model="apiKey"
          type="password"
          autocomplete="off"
          spellcheck="false"
          :placeholder="hasApiKey ? __('Enter a new key to replace the saved one') : __('Paste your MailerLite API key')"
          :disabled="state === 'loading'"
          class="block w-full rounded-md border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-800 px-3 py-2 text-sm text-gray-900 dark:text-gray-100 shadow-sm focus:outline-none disabled:opacity-50"
          @input="onApiKeyInput"
        />
        <p class="text-xs text-gray-500 dark:text-gray-400">
          {{ __('Your MailerLite API key. Stored encrypted at rest.') }}
        </p>
      </div>

      <div class="mt-6 flex items-center gap-3">
        <button
          type="button"
          :disabled="state === 'loading'"
          class="inline-flex items-center justify-center rounded-md border border-gray-300 dark:border-gray-700 bg-gradient-to-b from-white to-gray-100 dark:from-gray-800 dark:to-gray-900 px-4 py-2 text-sm font-medium text-gray-900 dark:text-gray-100 shadow-sm hover:to-gray-200 dark:hover:to-gray-900 focus:outline-none disabled:opacity-50 disabled:cursor-not-allowed"
          @click="onTestConnection"
        >
          {{ buttonLabel }}
        </button>
        <span
          v-if="statusMessage"
          class="text-sm"
          :class="statusClasses"
          :data-state="state"
        >
          {{ statusMessage }}
        </span>
      </div>

      <div class="mt-8 flex items-center justify-end gap-3 border-t border-gray-200 dark:border-gray-700 pt-6">
        <button
          type="submit"
          :disabled="apiKey === '' || state === 'loading' || isSaving"
          class="inline-flex items-center justify-center rounded-md border border-purple-500 bg-purple-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-purple-900 focus:outline-none disabled:opacity-50 disabled:cursor-not-allowed"
        >
          {{ isSaving ? __('Saving...') : __('Save') }}
        </button>
      </div>
    </form>
  </div>
</template>

<script setup>
import { ref, computed, onUnmounted, getCurrentInstance } from 'vue';

// Statamic exposes $axios + $toast via Vue's globalProperties (see vendor
// bootstrap/statamic.js:271, mirrored in CreateForm.vue:27). They are NOT
// available as $axios — only $toast is dual-exposed as a Statamic
// getter; $axios is globalProperties-only. Pull them off the instance.
const { $axios, $toast } = getCurrentInstance().appContext.config.globalProperties;

/**
 * UI-SPEC §Test Connection State Machine.
 * 7 mutually-exclusive states: idle, loading, success, error-validation,
 * error-http, error-empty-key, error-rate-limited.
 */
const props = defineProps({
  hasApiKey: { type: Boolean, default: false },
  updateUrl: { type: String, required: true },
  testConnectionUrl: { type: String, required: true },
});

const apiKey = ref('');
const isSaving = ref(false);
const state = ref('idle');
let autoClearTimer = null;

function __ (key) {
  return (typeof window !== 'undefined' && typeof window.__ === 'function') ? window.__(key) : key;
}

const buttonLabel = computed(() => state.value === 'loading' ? __('Testing...') : __('Test connection'));

const statusMessage = computed(() => {
  switch (state.value) {
    case 'idle': return '';
    case 'loading': return __('Checking your API key...');
    case 'success': return __('Connection successful.');
    case 'error-validation': return __('Invalid API key — double-check the value and try again.');
    case 'error-http': return __("Couldn't reach MailerLite — please try again in a moment.");
    case 'error-empty-key': return __('Enter an API key first.');
    case 'error-rate-limited': return __('Too many tests — wait a minute and try again.');
    default: return '';
  }
});

const statusClasses = computed(() => {
  switch (state.value) {
    case 'success': return 'text-green-700 dark:text-green-400 font-medium';
    case 'loading': return 'text-gray-500 dark:text-gray-400';
    case 'error-validation':
    case 'error-http':
    case 'error-empty-key':
    case 'error-rate-limited':
      return 'text-red-700 dark:text-red-400 font-medium';
    default: return 'text-gray-500 dark:text-gray-400';
  }
});

function onApiKeyInput () {
  if (state.value !== 'idle' && state.value !== 'loading') {
    clearAutoClearTimer();
    state.value = 'idle';
  }
}

function startAutoClearTimer () {
  clearAutoClearTimer();
  autoClearTimer = setTimeout(() => {
    state.value = 'idle';
  }, 60000);
}

function clearAutoClearTimer () {
  if (autoClearTimer !== null) {
    clearTimeout(autoClearTimer);
    autoClearTimer = null;
  }
}

onUnmounted(clearAutoClearTimer);

async function onTestConnection () {
  if (apiKey.value === '') {
    state.value = 'error-empty-key';
    startAutoClearTimer();
    return;
  }

  state.value = 'loading';
  try {
    const response = await $axios.post(props.testConnectionUrl, {
      api_key: apiKey.value,
    });
    console.log('[mailerlite] test-connection response', { status: response.status, data: response.data });
    if (response.data.success) {
      state.value = 'success';
    } else {
      switch (response.data.errorType) {
        case 'validation': state.value = 'error-validation'; break;
        case 'empty-key':  state.value = 'error-empty-key';  break;
        case 'http':       state.value = 'error-http';       break;
        default:           state.value = 'error-http';       break;
      }
    }
  } catch (err) {
    console.error('[mailerlite] test-connection failed', {
      status: err?.response?.status,
      data: err?.response?.data,
      message: err?.message,
    });
    if (err && err.response && err.response.status === 429) {
      state.value = 'error-rate-limited';
    } else if (err && err.response && err.response.data && err.response.data.errorType === 'validation') {
      state.value = 'error-validation';
    } else {
      state.value = 'error-http';
    }
  } finally {
    startAutoClearTimer();
  }
}

async function onSave () {
  if (apiKey.value === '') return;

  isSaving.value = true;
  try {
    await $axios.patch(props.updateUrl, {
      api_key: apiKey.value,
    });
    $toast.success(__('Settings saved.'));
    apiKey.value = '';
    state.value = 'idle';
    setTimeout(() => window.location.reload(), 600);
  } catch (err) {
    // Surface the actual failure mode so we can see what's going wrong in the browser toast.
    // Removed once Save is verified working end-to-end.
    console.error('[mailerlite] save failed', err);
    const status = err?.response?.status;
    const body = err?.response?.data;
    const bodyPreview = typeof body === 'string'
      ? body.slice(0, 120)
      : JSON.stringify(body || {}).slice(0, 120);
    if (status === 422) {
      const messages = body && body.errors
        ? Object.values(body.errors).flat().join(' ')
        : __('Validation failed.');
      $toast.error(messages);
    } else {
      $toast.error(`Save failed: HTTP ${status ?? '(no response)'} — ${bodyPreview}`);
    }
  } finally {
    isSaving.value = false;
  }
}
</script>
