<template>
  <el-skeleton v-for="day in 3" :key="day" animated :style="cssVars">
    <template #template>
      <div class="am-advsc__list-day">
        <el-skeleton-item variant="p" class="is-first" style="height: 21px" />
        <div class="am-advsc__list-day-slots">
          <el-skeleton-item v-for="item in 4" :key="item" style="width: 93px; height: 28px" />
        </div>
      </div>
    </template>
  </el-skeleton>
</template>

<script setup>
import { computed, inject } from 'vue'

import { useColorTransparency } from '../../../assets/js/common/colorManipulation'

let amColors = inject('amColors')

let cssVars = computed(() => ({
  '--am-c-advsc-bgr-op10': useColorTransparency(amColors.value.colorMainText, 0.1),
}))
</script>

<script>
export default {
  name: 'AmAdvancedSlotListSkeleton',
}
</script>
