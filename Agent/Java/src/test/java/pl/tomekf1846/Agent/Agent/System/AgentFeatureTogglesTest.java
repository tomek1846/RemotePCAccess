package pl.tomekf1846.Agent.Agent.System;

import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;

import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

class AgentFeatureTogglesTest {

    @AfterEach
    void tearDown() {
        System.clearProperty("remoteaccessor.agent.flag.EnableRemoteShutdown");
        AgentFeatureToggles.resetForTests();
    }

    @Test
    void defaultsAreEnabled() {
        AgentFeatureToggles.resetForTests();
        for (AgentFeatureToggles.Flag flag : AgentFeatureToggles.Flag.values()) {
            assertTrue(AgentFeatureToggles.isEnabled(flag),
                    () -> flag.name() + " should default to enabled");
        }
    }

    @Test
    void systemPropertyOverrideDisablesFlag() {
        System.setProperty("remoteaccessor.agent.flag.EnableRemoteShutdown", "0");
        AgentFeatureToggles.resetForTests();
        assertFalse(AgentFeatureToggles.isEnabled(AgentFeatureToggles.Flag.REMOTE_SHUTDOWN));
    }
}
