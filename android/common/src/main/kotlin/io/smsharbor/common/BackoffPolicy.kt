package io.smsharbor.common

import kotlin.math.min
import kotlin.random.Random

/**
 * Capped exponential backoff with jitter and crash-loop safe-mode guard.
 */
class BackoffPolicy(
    private val baseMs: Long = 5_000L,
    private val maxMs: Long = 300_000L,
    private val safeModeThreshold: Int = 5
) {
    private var consecutiveFailures = 0

    fun recordSuccess() {
        consecutiveFailures = 0
    }

    fun recordFailure(): Pair<Long, Boolean> {
        consecutiveFailures++
        val inSafeMode = consecutiveFailures >= safeModeThreshold
        val exp = min(maxMs, baseMs * (1L shl min(6, consecutiveFailures - 1)))
        val jitter = Random.nextLong(0L, maxOf(1L, exp / 5L))
        return (exp + jitter) to inSafeMode
    }
}
