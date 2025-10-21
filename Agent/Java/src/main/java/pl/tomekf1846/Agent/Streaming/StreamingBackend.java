package pl.tomekf1846.Agent.Streaming;

/**
 * Describes the hardware profile available for FFmpeg acceleration.
 */
public enum StreamingBackend {
    INTEL(true),
    NVIDIA(true),
    AMD(true),
    CPU_FALLBACK(false);

    private final boolean hardwareAccelerated;

    StreamingBackend(boolean hardwareAccelerated) {
        this.hardwareAccelerated = hardwareAccelerated;
    }

    /**
     * Indicates whether this backend uses a dedicated hardware encoder.
     *
     * @return {@code true} when hardware acceleration is used, {@code false} otherwise.
     */
    public boolean isHardwareAccelerated() {
        return hardwareAccelerated;
    }
}
