package pl.tomekf1846.Agent.Agent.Streaming;

/**
 * Describes the hardware profile available for FFmpeg acceleration.
 */
public enum StreamingBackend {
    INTEL(true),
    NVIDIA(true),
    AMD(true),
    CPU_FALLBACK(false);

    StreamingBackend(boolean hardwareAccelerated) {
    }

}
