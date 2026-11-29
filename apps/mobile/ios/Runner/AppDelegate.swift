import Flutter
import GoogleMaps
import UIKit
import AVFAudio

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  private var completionPlayer: AVAudioPlayer?
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    if let mapsKey = Bundle.main.object(forInfoDictionaryKey: "GOOGLE_MAPS_API_KEY") as? String,
       !mapsKey.isEmpty,
       !mapsKey.hasPrefix("$(") {
      GMSServices.provideAPIKey(mapsKey)
    }
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)
    let voiceChannel = FlutterMethodChannel(
      name: "com.vtsa.vtsa_mobile/charging_voice",
      binaryMessenger: engineBridge.applicationRegistrar.messenger()
    )
    voiceChannel.setMethodCallHandler { [weak self] call, result in
      guard call.method == "preview" else {
        result(FlutterMethodNotImplemented)
        return
      }
      let arguments = call.arguments as? [String: Any]
      guard let voice = arguments?["voice"] as? String, ["en", "tl"].contains(voice),
        let url = Bundle.main.url(forResource: "charging_complete_\(voice)", withExtension: "wav") else {
        result(FlutterError(code: "invalid_voice", message: "Voice preview unavailable", details: nil))
        return
      }
      do {
        self?.completionPlayer?.stop()
        // Ambient playback respects the silent switch and other audio.
        try AVAudioSession.sharedInstance().setCategory(.ambient, mode: .default)
        self?.completionPlayer = try AVAudioPlayer(contentsOf: url)
        self?.completionPlayer?.play()
        result(nil)
      } catch {
        result(FlutterError(code: "audio_unavailable", message: "Voice preview unavailable", details: nil))
      }
    }
  }
}
