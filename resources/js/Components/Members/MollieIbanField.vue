<template>
  <div>
    <IbanInput
      v-if="revealed"
      ref="ibanInputRef"
      :model-value="modelValue"
      placeholder="DE89 3704 0044 0532 0130 00"
      @update:model-value="value => emit('update:modelValue', value)"
      @validation-change="validation => emit('validation-change', validation)"
    />

    <template v-else>
      <div class="relative">
        <input
          :value="maskedDisplay"
          type="text"
          readonly
          aria-label="IBAN (maskiert)"
          class="field w-full px-3 py-2 pr-11 font-mono text-ink-secondary"
          :class="masked.status === 'loading' ? 'italic' : ''"
        />
        <div class="absolute inset-y-0 right-0 flex items-center pr-2">
          <Tooltip position="top" teleport text="IBAN anzeigen und bearbeiten">
            <button
              type="button"
              class="flex items-center justify-center w-8 h-8 rounded-md text-brand-ink hover:text-brand-ink-strong hover:bg-fill disabled:opacity-50 disabled:cursor-not-allowed"
              aria-label="IBAN anzeigen und bearbeiten"
              :disabled="revealing"
              @click="reveal"
            >
              <RefreshCw v-if="revealing" class="w-4 h-4 animate-spin" aria-hidden="true" />
              <Eye v-else class="w-4 h-4" aria-hidden="true" />
            </button>
          </Tooltip>
        </div>
      </div>

      <p v-if="revealError" class="mt-1 text-danger text-sm flex items-center gap-1" role="alert">
        <XCircle class="w-3 h-3 flex-shrink-0" aria-hidden="true" />
        {{ revealError }}
      </p>
      <p v-else class="mt-1 text-xs text-ink-muted">
        Die IBAN wird von Mollie verwaltet. Zum Speichern bitte über das Auge anzeigen.
      </p>
    </template>
  </div>
</template>

<script setup>
// IBAN field of the edit dialog for a direct debit whose account data Mollie
// holds. Starts with the masked IBAN; the full number is only requested from
// Mollie when the operator explicitly reveals it, and becomes editable then.
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import { Eye, RefreshCw, XCircle } from '@lucide/vue'
import IbanInput from '@/Components/IbanInput.vue'
import Tooltip from '@/Components/Tooltip.vue'

const props = defineProps({
  modelValue: {
    type: String,
    default: ''
  },
  memberId: {
    type: [Number, String],
    required: true
  },
  paymentMethod: {
    type: Object,
    required: true
  }
})

const emit = defineEmits(['update:modelValue', 'validation-change', 'revealed'])

const REVEAL_ERROR = 'Die IBAN konnte nicht von Mollie abgerufen werden.'

const routeParams = () => ({
  member: props.memberId,
  paymentMethod: props.paymentMethod.id
})

const masked = reactive({ status: 'loading', value: null })

const maskedDisplay = computed(() => {
  if (masked.status === 'loading') {
    return 'Wird von Mollie abgerufen …'
  }

  return masked.value || props.paymentMethod.masked_iban || '****'
})

const revealed = ref(false)
const revealing = ref(false)
const revealError = ref(null)
const ibanInputRef = ref(null)

const loadMasked = async () => {
  try {
    const { data } = await axios.get(route('members.payment-methods.mollie-iban', routeParams()))
    Object.assign(masked, { status: 'loaded', value: data.masked_iban })
  } catch {
    // Falls back to the locally known masked IBAN, revealing still works.
    Object.assign(masked, { status: 'error', value: null })
  }
}

const reveal = async () => {
  if (revealing.value) {
    return
  }

  revealing.value = true
  revealError.value = null

  try {
    const { data } = await axios.get(route('members.payment-methods.mollie-iban.reveal', routeParams()))
    emit('update:modelValue', data.iban)
    emit('revealed', data.iban)
    revealed.value = true
    await nextTick()
    ibanInputRef.value?.focus()
  } catch (error) {
    revealError.value = error.response?.data?.message || REVEAL_ERROR
  } finally {
    revealing.value = false
  }
}

onMounted(() => {
  // Saving needs a visible, valid IBAN, so the masked state never counts as valid.
  emit('validation-change', { isValid: false, errors: [], country: '', countryName: '' })
  loadMasked()
})
</script>
