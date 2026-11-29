package com.vtsa.vtsa_mobile

import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.Notification
import android.app.PendingIntent
import android.content.Intent
import android.media.AudioAttributes
import android.media.MediaPlayer
import android.net.Uri
import android.os.Build

import io.flutter.embedding.android.FlutterFragmentActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterFragmentActivity() {
    private var voicePlayer: MediaPlayer? = null
    private var voiceChannel: MethodChannel? = null

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        intent.getStringExtra("charging_completed_session")?.let {
            voiceChannel?.invokeMethod("opened", it)
            intent.removeExtra("charging_completed_session")
        }
    }

    private fun chargingChannels() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) return
        val manager = getSystemService(NotificationManager::class.java)
        for ((voice, name) in mapOf("en" to "English", "tl" to "Tagalog", "off" to "Text only")) {
            val channel = NotificationChannel("charging_completion_${voice}_v1", "Charging complete · $name", NotificationManager.IMPORTANCE_HIGH)
            channel.description = "Your charging session has completed"
            val sound = if (voice == "off") android.provider.Settings.System.DEFAULT_NOTIFICATION_URI
                else Uri.parse("android.resource://$packageName/raw/charging_complete_$voice")
            channel.setSound(sound, AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_NOTIFICATION).build())
            manager.createNotificationChannel(channel)
        }
    }

    private fun showCompletion(session: String, voice: String) {
        val manager = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N && !manager.areNotificationsEnabled()) return
        val open = Intent(this, MainActivity::class.java).putExtra("charging_completed_session", session)
            .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP)
        val id = session.hashCode()
        val pending = PendingIntent.getActivity(this, id, open, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        val builder = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O)
            Notification.Builder(this, "charging_completion_${voice}_v1") else Notification.Builder(this)
        builder.setSmallIcon(R.mipmap.ic_launcher).setContentTitle("Charging complete")
            .setContentText(if (voice == "tl") "Tapos na ang iyong pag-charge." else "Your charging session is complete.")
            .setContentIntent(pending).setAutoCancel(true).setOnlyAlertOnce(true)
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) {
            builder.setSound(if (voice == "off") android.provider.Settings.System.DEFAULT_NOTIFICATION_URI
                else Uri.parse("android.resource://$packageName/raw/charging_complete_$voice"))
        }
        manager.notify("charging-$session", id, builder.build())
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        chargingChannels()
        voiceChannel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "com.vtsa.vtsa_mobile/charging_voice")
        voiceChannel?.setMethodCallHandler { call, result ->
            val voice = call.argument<String>("voice") ?: "off"
            if (call.method == "initialSession") {
                val session = intent.getStringExtra("charging_completed_session")
                intent.removeExtra("charging_completed_session")
                result.success(session)
            } else if (voice !in setOf("en", "tl", "off")) {
                result.error("invalid_voice", "Unsupported voice", null)
            } else if (call.method == "preview") {
                voicePlayer?.release()
                voicePlayer = MediaPlayer.create(this, if (voice == "tl") R.raw.charging_complete_tl else R.raw.charging_complete_en)
                voicePlayer?.setOnCompletionListener { it.release(); voicePlayer = null }
                voicePlayer?.start()
                result.success(null)
            } else if (call.method == "notify") {
                val session = call.argument<String>("session_id") ?: ""
                if (!Regex("^[0-9A-HJKMNP-TV-Z]{26}$", RegexOption.IGNORE_CASE).matches(session)) result.error("invalid_session", "Invalid session", null)
                else { showCompletion(session, voice); result.success(null) }
            } else result.notImplemented()
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel("driver_notices", "Driver updates", NotificationManager.IMPORTANCE_HIGH)
            channel.description = "Maintenance, announcements and promotions from Power Solutions"
            getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
        }
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "com.vtsa.vtsa_mobile/payment_apps")
            .setMethodCallHandler { call, result ->
                if (call.method != "open") {
                    result.notImplemented()
                    return@setMethodCallHandler
                }

                val packageName = call.argument<String>("package")
                if (packageName !in setOf("com.globe.gcash.android", "com.paymaya")) {
                    result.error("unsupported_app", "Unsupported payment app", null)
                    return@setMethodCallHandler
                }

                val launch = packageManager.getLaunchIntentForPackage(packageName!!)
                if (launch == null) {
                    result.success(false)
                } else {
                    startActivity(launch)
                    result.success(true)
                }
            }
    }

    override fun onDestroy() {
        voicePlayer?.release()
        voicePlayer = null
        voiceChannel?.setMethodCallHandler(null)
        super.onDestroy()
    }
}
