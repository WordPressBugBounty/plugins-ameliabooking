<template>
  <div class="am-radio-group-wrapper">
    <el-radio-group
      ref="amRadioGroup"
      v-model="model"
      class="am-radio-group"
      v-bind="forwardedProps"
      :text-color="textColor"
      :fill="fill"
      :props="propsData"
      @change="(eventLabel) => $emit('change', eventLabel)"
    >
      <slot />
    </el-radio-group>
  </div>
</template>

<script setup>
import { computed, ref, toRefs } from 'vue'

const props = defineProps({
  modelValue: {
    type: [String, Number, Boolean],
  },
  size: {
    type: String,
    default: 'default',
    validator(value) {
      return ['default', 'medium', 'small'].includes(value)
    },
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  textColor: {
    type: String,
  },
  fill: {
    type: String,
  },
  validateEvent: {
    type: Boolean,
    default: true,
  },
  ariaLabel: {
    type: String,
  },
  id: {
    type: String,
  },
  name: {
    // * native name attribute
    type: String,
  },
  options: {
    // * radio options data; value/label/disabled keys can be customized via propsData
    type: Array,
  },
  propsData: {
    // * configuration for options keys (maps to Element Plus `props`)
    type: Object,
  },
  type: {
    // * radio type ('radio' | 'button')
    type: String,
    default: 'radio',
  },
})

/**
 * Component Emits
 **/
const emits = defineEmits(['change', 'update:modelValue'])

/**
 * Forward EP props without Amelia-only propsData alias
 */
const forwardedProps = computed(() => {
  const { propsData: _propsData, ...rest } = props
  return rest
})

/**
 * Component model
 */
let { modelValue } = toRefs(props)

let model = computed({
  get: () => modelValue.value,
  set: (val) => {
    emits('update:modelValue', val)
  },
})

/**
 * Component reference
 */
const amRadioGroup = ref()
</script>

<style lang="scss">
.am-radio-group-wrapper {
  .el-radio-group {
    display: flex;
    flex-direction: column;
  }
}
</style>
