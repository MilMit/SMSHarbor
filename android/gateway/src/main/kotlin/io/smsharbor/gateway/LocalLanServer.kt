package io.smsharbor.gateway

import android.content.Context
import android.net.nsd.NsdManager
import android.net.nsd.NsdServiceInfo
import java.io.BufferedReader
import java.io.InputStreamReader
import java.io.OutputStreamWriter
import java.net.InetAddress
import java.net.ServerSocket
import java.util.concurrent.atomic.AtomicBoolean

/**
 * Explicit owner-enabled Local LAN Mode.
 * Advertises ONLY a minimal mDNS service ID (_smsharbor._tcp) without PII, numbers, or secrets.
 */
class LocalLanServer(private val context: Context, private val serviceId: String) {
    private val running = AtomicBoolean(false)
    private var serverSocket: ServerSocket? = null
    private var nsdManager: NsdManager? = null
    private var regListener: NsdManager.RegistrationListener? = null

    fun start(bindAddress: InetAddress) {
        if (!running.compareAndSet(false, true)) return
        val ss = ServerSocket(0, 16, bindAddress)
        serverSocket = ss
        registerMdns(ss.localPort)
        Thread({
            while (running.get() && !ss.isClosed) {
                try {
                    val client = ss.accept()
                    client.soTimeout = 5000
                    val reader = BufferedReader(InputStreamReader(client.getInputStream()))
                    val line = reader.readLine() ?: ""
                    val out = OutputStreamWriter(client.getOutputStream())
                    if (line.startsWith("GET /health ")) {
                        val body = "{\"status\":\"ok\",\"mode\":\"local_lan\",\"service_id\":\"$serviceId\"}"
                        out.write("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ${body.length}\r\n\r\n$body")
                    } else {
                        out.write("HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\n\r\n")
                    }
                    out.flush()
                    client.close()
                } catch (_: Exception) {
                }
            }
        }, "SMSHarbor-LAN").start()
    }

    fun stop() {
        running.set(false)
        try { serverSocket?.close() } catch (_: Exception) {}
        regListener?.let {
            try { nsdManager?.unregisterService(it) } catch (_: Exception) {}
        }
    }

    private fun registerMdns(port: Int) {
        val mgr = context.getSystemService(Context.NSD_SERVICE) as NsdManager
        nsdManager = mgr
        val info = NsdServiceInfo().apply {
            serviceName = "SMSHarbor-$serviceId"
            serviceType = "_smsharbor._tcp."
            setPort(port)
        }
        val listener = object : NsdManager.RegistrationListener {
            override fun onServiceRegistered(NsdServiceInfo: NsdServiceInfo) {}
            override fun onRegistrationFailed(serviceInfo: NsdServiceInfo, errorCode: Int) {}
            override fun onServiceUnregistered(arg0: NsdServiceInfo) {}
            override fun onUnregistrationFailed(serviceInfo: NsdServiceInfo, errorCode: Int) {}
        }
        regListener = listener
        mgr.registerService(info, NsdManager.PROTOCOL_DNS_SD, listener)
    }
}
