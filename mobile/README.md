# PK-PPMTS Mobile

The Android and iOS app uses the existing PPMS CodeIgniter 4 and MySQL backend. Sign in with an existing **Production Personnel** account. Preparing worksheets and uploading offline records also requires the assigned department and offline production permissions.

## Use the workspace

1. Sign in while connected to PPMS. Select **Prepare this device** to download current, published worksheets and their reference values.
2. Open a worksheet and select **Save draft** to keep it on the device, or **Queue submission** to put it in the upload queue.
3. The app retries queued work when connectivity returns or when it resumes with a connection. **Sync now** also checks the queue. A record becomes **Submitted** only after the server confirms it. If PPMS rejects it, open **Needs correction**, make the changes and queue it again.

You can reopen the workspace offline during the active PPMS session. After the token expires, sign in again with the same account to recover drafts and resume uploads. Account and server scopes keep each person's local data separate. Records previously loaded with the same filters and page are available offline. The server finalizes validation, calculations, lot movements and review workflow.

## Development

From this directory, start an Android emulator or connect a device and run the app.

```sh
flutter pub get
flutter run
```

Enter the HTTPS address of your PPMS installation. Set `--dart-define=PPMS_SERVER_URL=https://your-ppms-server` to prefill the address.

For Android debug builds, enter `http://10.0.2.2:8080` to reach a server listening on your computer's loopback interface. On a phone connected to the same network, enter the server's private IPv4 URL. Use development credentials for these HTTP connections. Production builds require HTTPS.

For iOS development, run the same commands on macOS with Xcode and an iOS simulator or device.

## Architecture

- `lib/presentation` contains Flutter views and Riverpod view models. GoRouter redirects signed-out users to sign-in.
- `lib/domain` defines worksheet, draft, session and record models and the repository contracts.
- `lib/data` implements those contracts with Dio, Sqflite `^2.4.7`, Flutter Secure Storage and Connectivity Plus. SQLite stores worksheet packs, record snapshots and the outbox. Bearer tokens live in Secure Storage.

Run `flutter analyze` and `flutter test` to check the mobile code and exercise the SQLite queue's restart, account isolation and replay behavior.
