# Skynet for Android

Two native apps (Kotlin + Jetpack Compose) that talk to your PC's Skynet over Tailscale. The models never run on the phone: speech-to-text, the brain and text-to-speech all stay on the PC.

| Module | What it is |
|---|---|
| `core` | Pairing (QR scan with zxing, no Google Play services), the `/mobile` API client, credentials encrypted with an Android Keystore key, and the shared Compose UI. |
| `app` | The production app: chat with voice and settings. Needs a device paired with `device:pair`. |
| `lab` | The test lab: the tabs of `tools/model-lab` (Chat with tool toggles and turn timings, Tools, Brain, STT, TTS, Decision, Pipeline) plus its sidebar as "Sistema". Needs a device paired with `device:pair --lab`. |

## Pair a phone

Set up `/mobile` on the PC first (README, "Android apps"). Then run:

```bash
php artisan device:pair "Pixel"          # production app
php artisan device:pair "Pixel" --lab    # test lab (it can also chat)
```

Open the app and scan the code, or paste the `skynet://pair?…` link. The token is kept encrypted on the phone and the apps opt out of Android backups. Unpairing in the app revokes the token on the PC as well.

## Test lab

Chat and Tools talk to the Skynet app (`/mobile/chat`, `/mobile/tools`). The model tabs go through `/mobile/lab/*` to the model lab server, so `docker compose -f docker/models/compose.yaml up -d` must be running on the PC. Brain streams tokens as they arrive. "Sistema" polls GPU, llama-server averages and container use every 2 s while it's open.

## Voice

- **Push-to-talk:** hold the mic button. The app records 16 kHz WAV and sends it to `/mobile/chat`; the PC's Whisper transcribes it and runs the turn.
- **Replies aloud:** the PC's TTS (`/mobile/tts`) speaks them. You can turn this off or change the speed under Ajustes → Voz.
- **Hands-free** (the ear icon in Chat): a microphone foreground service listens with an energy-based voice detector (`SpeechSegmenter`). Each short clip of speech goes to `/mobile/voice/wake`, where the PC's Whisper checks it for the wake word (`VOICE_WAKE_WORDS`). "Oye Skynet, ¿qué tengo mañana?" runs at once. "Oye Skynet" on its own gets a beep, and then the app records the command. The mic is off while Skynet thinks and speaks.

No model runs on the phone, and audio only ever goes to your PC.

## Build

You need JDK 17+ and the Android SDK (`ANDROID_HOME`, or `local.properties` with `sdk.dir`).

```bash
./gradlew :core:testDebugUnitTest :lab:testDebugUnitTest   # unit tests
./gradlew :app:assembleDebug :lab:assembleDebug
./gradlew :app:assembleRelease :lab:assembleRelease   # minified, signed with the debug key
adb install -r app/build/outputs/apk/debug/app-debug.apk
```

Debug builds also allow plain HTTP to `10.0.2.2` (the PC from the emulator) and `localhost` (`adb reverse tcp:8010 tcp:8010`), so you can pair against `composer dev`: `MOBILE_PUBLIC_URL=http://10.0.2.2:8010 php artisan device:pair`. Release builds only use HTTPS.

CI (`.github/workflows/android.yml`) runs the unit tests and uploads both release APKs as an artifact. Each CI run signs with a fresh debug key, so to update an installed CI build, uninstall it first.
