# Local Stripe Checkout and Billing mock (server.php, billing.php): a pay page for Checkout Sessions created on
# stripe-mock, and the subscriptions, schedules and invoices stripe-mock keeps no state for (prices.json: the stand's prices).
FROM php:8.4-cli-alpine
COPY server.php billing.php prices.json /app/
WORKDIR /app
# Several workers: the pay page stays responsive while a refund's webhooks are being posted.
ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "/app/server.php"]
