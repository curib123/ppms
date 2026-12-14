# PPMS Mobile

Android and iOS app for signing in to PPMS and browsing production records. The server applies the same account and department permissions as the web app. Search, status filters and paging run on the server. A record opens a read-only summary with its date, status, revision, version and ID.

From this directory, connect an Android device or start an emulator, then run:

```sh
flutter pub get
flutter run
```

Enter the HTTPS address of your PPMS installation and sign in with your existing account. You can prefill the address with `flutter run --dart-define=PPMS_SERVER_URL=https://your-ppms-server`. The app keeps the access token in memory and asks you to sign in again after a restart or session expiry.

For Android emulator development, enter `http://10.0.2.2:8080` to reach the PPMS development server on your computer. Use development credentials with the debug build.

For iOS development, run the same commands on macOS with Xcode and an iOS simulator or device.
