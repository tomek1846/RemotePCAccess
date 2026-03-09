package pl.tomekf1846.Agent.Panel.System;

import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;

import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

class PanelFeatureTogglesTest {

    @AfterEach
    void tearDown() {
        System.clearProperty("remoteaccessor.panel.flag.IdentityHeaders");
        PanelFeatureToggles.resetForTests();
    }

    @Test
    void defaultsAreEnabled() {
        PanelFeatureToggles.resetForTests();
        for (PanelFeatureToggles.Flag flag : PanelFeatureToggles.Flag.values()) {
            assertTrue(PanelFeatureToggles.isEnabled(flag),
                    () -> flag.name() + " should default to enabled");
        }
    }

    @Test
    void systemPropertyOverrideDisablesFlag() {
        System.setProperty("remoteaccessor.panel.flag.IdentityHeaders", "0");
        PanelFeatureToggles.resetForTests();
        assertFalse(PanelFeatureToggles.isEnabled(PanelFeatureToggles.Flag.IDENTITY_HEADERS));
    }
}
