function isStripeEmployeeConnectAvailable(stripeSettings) {
  return !stripeSettings || stripeSettings.employeeConnectAvailable !== false
}

export { isStripeEmployeeConnectAvailable }
