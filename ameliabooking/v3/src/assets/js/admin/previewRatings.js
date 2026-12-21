import { useRatingTargets } from '../public/ratings'

// Sample data for the Customize preview, which has no real reviews to show
const previewRatingSummaries = [
  { averageRating: 4.8, reviewCount: 24 },
  { averageRating: 4.5, reviewCount: 9 },
  { averageRating: 5, reviewCount: 3 },
]

function usePreviewRating(index) {
  return previewRatingSummaries[Math.abs(index) % previewRatingSummaries.length]
}

function usePreviewRatingTargets(features, settings) {
  if (!features?.ratingsReviews) {
    return { employee: false, service: false }
  }

  return useRatingTargets(settings)
}

export { usePreviewRating, usePreviewRatingTargets }