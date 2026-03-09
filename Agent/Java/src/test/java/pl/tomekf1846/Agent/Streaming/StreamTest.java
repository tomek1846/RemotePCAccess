package pl.tomekf1846.Agent.Streaming;

import org.junit.jupiter.api.Test;
import pl.tomekf1846.Agent.Agent.Streaming.GraphicsAdapterDetector;
import pl.tomekf1846.Agent.Agent.Streaming.StreamConfiguration;
import pl.tomekf1846.Agent.Agent.Streaming.StreamingBackend;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotNull;
import static org.junit.jupiter.api.Assertions.assertTrue;

/**
 * Basic smoke tests verifying that the streaming subsystem initialises correctly in a headless environment.
 */
class StreamTest {

    @Test
    void detectorReturnsFallbackWhenNoGpuFound() {
        GraphicsAdapterDetector detector = new GraphicsAdapterDetector();
        StreamingBackend backend = detector.detect();
        assertNotNull(backend, "Detector must always return a backend");
    }

    @Test
    void configurationDefaultsAreApplied() {
        StreamConfiguration configuration = StreamConfiguration.loadOrDefaults("https://remoteaccessor.tomekf1846.pl/API");
        assertNotNull(configuration);
        assertEquals(1920, configuration.targetResolution().width);
        assertEquals(1080, configuration.targetResolution().height);
        assertEquals(60, configuration.targetFps());
        assertTrue(configuration.videoBitrate().toLowerCase().contains("m"));
    }
}
