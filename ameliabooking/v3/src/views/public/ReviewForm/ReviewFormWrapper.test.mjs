import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(new URL('./ReviewFormWrapper.vue', import.meta.url), 'utf8')

test('unavailable is a final state with its own string', () => {
  assert.match(source, /data\.status === 'unavailable'/)
  assert.match(source, /amLabels\.review_form_unavailable/)
  assert.doesNotMatch(
    source,
    /status === 'unavailable'[\s\S]{0,120}review_form_invalid_link/,
  )
  assert.match(source, /setUnrecoverableError\(amLabels\.review_form_unavailable\)/)
})

test('submit of a disabled feature does not show the retryable load error', () => {
  const submitStart = source.indexOf('const submitReview')
  const submit = source.slice(submitStart)
  assert.match(submit, /data\?\.status === 'unavailable'/)
  assert.match(submit, /setUnrecoverableError\(amLabels\.review_form_unavailable\)/)
  assert.doesNotMatch(submit, /review_form_load_error/)
})
