# SMS setup for BulanBotikaCare

SMS keys belong only on the Laravel backend. Never commit keys, include them in screenshots, or put them in frontend VITE_ variables.

## textbee (Android SIM gateway)

The frontend at https://botika-frontend.onrender.com uses the backend at https://botika-backend-x44e.onrender.com/api. In Render, open that backend web service, then Environment and add:

```dotenv
SMS_PROVIDER=textbee
TEXTBEE_API_KEY=your-private-textbee-key
TEXTBEE_DEVICE_ID=your-registered-android-device-id
```

Use the device ID shown in the textbee app/dashboard. Install the Android app from https://textbee.dev/download, register the phone, allow SMS permission, and keep the phone online and running in the background. An active SMS promo or load is still needed on its SIM. The free gateway plan currently allows 50 messages daily and 300 monthly; check the dashboard for remaining usage.

For a phone with two SIMs, select the loaded SIM as preferred in textbee. Alternatively set TEXTBEE_SIM_SLOT_INDEX=0 for SIM 1 or 1 for SIM 2 on Render. Leave it unset to use the phone's preferred SIM. This selects the slot, not a particular SIM card.

Deploy the updated backend code and save the environment changes with a restart/redeploy. docker/start.sh rebuilds Laravel's cached configuration automatically. Local changes alone do not update Render.

If the Render plan provides a Shell, run `php artisan botika:sms-check`. With textbee selected, this performs a read-only API request to verify the key and enabled device; it sends no SMS. An enabled device is not proof the phone is online or that a carrier delivered a message.

Then use one test account you control to trigger a single notification through BulanBotikaCare and check the receiving phone and textbee message status. Do not broadcast announcements as a connectivity test. Use test data rather than actual patient records.

## Existing Semaphore option

To select Semaphore manually, set SMS_PROVIDER=semaphore, SEMAPHORE_API_KEY, and SEMAPHORE_SENDER_NAME to an approved sender. This is also the default when SMS_PROVIDER is absent, so existing deployments are unchanged until deliberately switched. The check command checks its credits, active account and sender without sending an SMS.

Only the selected provider is called. textbee failures or quota limits never fall back to Semaphore, and sends are not automatically retried. This avoids duplicate texts or charges after ambiguous timeouts.

## Status and troubleshooting

Philippine mobile numbers may be entered as 09xxxxxxxxx, 9xxxxxxxxx, 639xxxxxxxxx, or +639xxxxxxxxx. Only one recipient is sent per call. Missing credentials produce logged without sending. Invalid numbers or rejected/unsuccessful requests produce failed.

The existing application status sent means accepted by the SMS API, not confirmed delivery to the recipient. For textbee, check final delivery in its dashboard and on the receiving phone. Offline phones can leave accepted messages queued. Check battery restrictions, SMS permission, SIM selection, signal, load/promo and free-plan quota when delivery is delayed.

References: https://textbee.dev/docs/api-reference and https://textbee.dev/pricing

## Background sending and performance

Ordinary notifications now use the database queue by default (SMS_QUEUE_ENABLED=true). Request reviews, dispensing, and announcements save the in-app notification and a durable SMS job before returning. Password reset codes and temporary passwords still wait for provider acceptance, so an account is not reported ready before its credentials can be sent.

The Docker startup runs Apache and a supervised SMS worker in the same Render web service. No additional paid worker is required. It polls the existing database queue every two seconds, restarts if it exits, and processes only the sms queue. A fresh deployment runs the new notification migration before the worker starts. The queue payload contains notification IDs only; queued recipient snapshots are encrypted and cleared after processing. Workers do not automatically retry an ambiguous send.

For local development outside Docker, run `php artisan queue:work database --queue=sms --sleep=2 --tries=1 --timeout=20` alongside the web server, or set SMS_QUEUE_ENABLED=false to retain synchronous sending. Never enable the queue without a running worker. Queued rows are not proof of SMS API acceptance; Sending means a worker claimed the job, and Sent retains the existing meaning of API acceptance rather than handset delivery. Old failed/logged notifications are not automatically re-sent.

Announcements are submitted to textbee in batches of up to 25 unique phone numbers rather than one HTTP request for each resident. Every resident retains an in-app record. Invalid destinations fail without a provider call. Password and medical notification contents are never placed in the queue payload or provider error logs.

The free Render service may still take about a minute to wake after inactivity. A background database queue does not prevent Render from sleeping: pending jobs resume when the service wakes. textbee also sends through one Android phone and its carrier, so phone connectivity, signal, SIM load, send delay, and provider quota still affect delivery. These changes improve application response time but do not guarantee immediate handset delivery.
