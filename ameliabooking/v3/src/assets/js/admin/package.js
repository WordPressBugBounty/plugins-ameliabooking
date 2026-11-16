function usePackageBookingPrice(reservation) {
  return (
    reservation.paymentSummary.subtotal -
    reservation.paymentSummary.discount +
    reservation.paymentSummary.tax
  )
}

export { usePackageBookingPrice }
