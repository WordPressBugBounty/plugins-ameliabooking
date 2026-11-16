<template>
  <!-- Birthday -->
  <el-form-item
    v-if="amCustomize.infoStep.options.birthday?.visibility"
    ref="primeFieldRef"
    class="am-fs__info-form__item am-info-birthday"
    prop="birthday"
    label-position="top"
    style="z-index: 10"
  >
    <template #label>
      <span class="am-fs__info-form__label">
        {{ amLabels.date_of_birth }}
      </span>
    </template>
    <AmDatePickerFull
      :existing-date="model"
      :persistent="false"
      :disabled="false"
      :clearable="true"
      :readonly="false"
      :input-placeholder="amLabels.enter_date_of_birth"
      :calendar-maximum-date="maximumDate"
      @selected-date="(dateString) => (model = dateString)"
      @clear-date="model = ''"
    />
  </el-form-item>
  <!-- /Birthday -->
</template>

<script setup>
import { inject, ref, computed } from 'vue'
import moment from 'moment'
import AmDatePickerFull from '../../../../_components/date-picker-full/AmDatePickerFull.vue'

let props = defineProps({
  modelValue: {
    type: String,
    default: '',
  },
})

let emits = defineEmits(['update:modelValue'])

const model = computed({
  get: () => props.modelValue,
  set: (val) => {
    emits('update:modelValue', val || '')
  },
})

let maximumDate = moment().add(1, 'day').startOf('day').format('YYYY-MM-DD HH:mm')
let primeFieldRef = ref(null)
let amLabels = inject('amLabels')
let amCustomize = inject('amCustomize')

defineExpose({
  primeFieldRef,
})
</script>

<script>
export default {
  name: 'BirthdayFormField',
}
</script>
