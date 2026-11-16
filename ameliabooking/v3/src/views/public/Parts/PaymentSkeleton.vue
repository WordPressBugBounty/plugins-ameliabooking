<template>
  <el-skeleton animated>
    <template #template>
      <div>
        <el-skeleton-item variant="h3" :style="{ width: '35%' }" />
      </div>

      <div>
        <el-skeleton-item variant="text" :style="{ marginTop: '8px' }" />
        <el-skeleton-item variant="text" :style="{ marginTop: '8px' }" />
      </div>

      <div v-if="settings.payments.coupons">
        <el-skeleton-item variant="text" :style="{ marginTop: '26px', height: '40px' }" />
      </div>

      <div>
        <el-skeleton-item variant="h3" :style="{ marginTop: '16px' }" />
      </div>

      <div v-if="multiplePayments">
        <el-skeleton-item variant="h3" :style="{ marginTop: '16px', width: '35%' }" />
      </div>

      <div v-if="multiplePayments" :style="{ display: 'flex', flexDirection: 'row' }">
        <el-skeleton-item
          variant="text"
          :style="{
            width: buttonWidthFull ? '' : '108px',
            display: 'inline-block',
            marginRight: '8px',
            height: '76px',
          }"
        />
        <el-skeleton-item
          variant="text"
          :style="{
            width: buttonWidthFull ? '' : '108px',
            display: 'inline-block',
            marginRight: '8px',
            height: '76px',
          }"
        />
      </div>
    </template>
  </el-skeleton>
</template>

<script setup>
defineProps({
  multiplePayments: {
    type: Boolean,
    default: false,
    required: true,
  },
  buttonWidthFull: {
    type: Boolean,
    default: false,
    required: true,
  },
})

const settings = inject('settings')
</script>
<script>
export default {
  name: 'PaymentSkeleton',
}
</script>

<style lang="scss"></style>
