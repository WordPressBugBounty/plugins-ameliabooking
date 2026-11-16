<template>
  <!-- Birthday -->
  <el-form-item
    v-if="amCustomize[pageRenderKey].infoStep.options.birthday?.visibility"
    class="am-fs__info-form__item"
    prop="birthday"
    label-position="top"
  >
    <template #label>
      <span class="am-fs__info-form__label">
        {{ labelsDisplay('date_of_birth') }}
      </span>
    </template>
    <AmDatePickerFull
      :existing-date="infoFormData.birthday"
      :persistent="false"
      :disabled="false"
      :clearable="true"
      :readonly="false"
      :input-placeholder="labelsDisplay('enter_date_of_birth')"
      :calendar-maximum-date="maximumDate"
      @selected-date="(dateString) => (infoFormData.birthday = dateString)"
      @clear-date="infoFormData.birthday = ''"
    />
  </el-form-item>
  <!-- /Birthday -->
</template>

<script setup>
import AmDatePickerFull from '../../../_components/date-picker-full/AmDatePickerFull.vue'
import { useReactiveCustomize } from '../../../../assets/js/admin/useReactiveCustomize.js'

import { computed, inject } from 'vue'
import moment from 'moment'

let langKey = inject('langKey')
let amLabels = inject('labels')

let pageRenderKey = inject('pageRenderKey')
const { amCustomize } = useReactiveCustomize()

function labelsDisplay(label) {
  let computedLabel = computed(() => {
    return amCustomize.value[pageRenderKey.value].infoStep.translations &&
      amCustomize.value[pageRenderKey.value].infoStep.translations[label] &&
      amCustomize.value[pageRenderKey.value].infoStep.translations[label][langKey.value]
      ? amCustomize.value[pageRenderKey.value].infoStep.translations[label][langKey.value]
      : amLabels[label]
  })

  return computedLabel.value
}

let maximumDate = moment().add(1, 'day').startOf('day').format('YYYY-MM-DD HH:mm')
let infoFormData = inject('infoFormData')
</script>

<script>
export default {
  name: 'BirthdayFormField',
}
</script>
