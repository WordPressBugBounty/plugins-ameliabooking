<template>
  <!-- Radio Group -->
  <div class="am-checkbox-group-wrapper">
    <el-checkbox-group
      ref="AmCheckboxGroup"
      v-model="model"
      class="am-checkbox-group"
      v-bind="forwardedProps"
      :min="min"
      :max="max"
      :text-color="textColor"
      :fill="fill"
      :props="propsData"
      @change="(eventLabel) => $emit('change', eventLabel)"
    >
      <slot />
    </el-checkbox-group>
  </div>
</template>

<script setup>
import { computed, ref, toRefs } from 'vue'

/**
 * Component Props
 */
const props = defineProps({
  modelValue: {
    type: Array,
    default: () => [],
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
  min: {
    type: Number,
  },
  max: {
    type: Number,
  },
  textColor: {
    type: String,
  },
  fill: {
    type: String,
  },
  ariaLabel: {
    // * native aria-label attribute
    type: String,
  },
  tag: {
    // * element tag of the checkbox group
    type: String,
    default: 'div',
  },
  validateEvent: {
    // * whether to trigger form validation
    type: Boolean,
    default: true,
  },
  options: {
    // * data of the options; value/label/disabled keys can be customized via propsData
    type: Array,
  },
  propsData: {
    // * configuration for options keys (maps to Element Plus `props`)
    type: Object,
  },
  type: {
    // * component type to render options ('checkbox' | 'button')
    type: String,
    default: 'checkbox',
  },
})

/**
 * Component Emits
 * */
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
const AmCheckboxGroup = ref()
</script>

<style lang="scss">
.am-checkbox-group-wrapper {
  .am-checkbox-group {
  }
}
</style>
