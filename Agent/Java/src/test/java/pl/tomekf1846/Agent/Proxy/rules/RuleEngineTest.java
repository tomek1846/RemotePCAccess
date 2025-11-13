package pl.tomekf1846.Agent.Proxy.rules;

import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import pl.tomekf1846.Agent.Agent.Proxy.rules.*;

import java.util.List;
import java.util.Optional;

import static org.junit.jupiter.api.Assertions.*;

class RuleEngineTest {
    private RuleEngine engine;

    @BeforeEach
    void setUp() {
        engine = new RuleEngine();
        RuleSet set = RuleSet.of("test", List.of(
                new RuleDefinition(RuleType.DOMAIN, "blocked.com"),
                new RuleDefinition(RuleType.WILDCARD, "*.bad-domain.net"),
                new RuleDefinition(RuleType.URL_REGEX, "https://danger.example.com/.*")
        ), List.of("bank.trusted.com", "*.safe.net"), null);
        engine.loadRuleSet(set);
    }

    @Test
    void shouldBlockExactDomain() {
        Optional<RuleMatch> match = engine.shouldBlock("http://blocked.com/index", "blocked.com");
        assertTrue(match.isPresent());
        assertEquals(RuleType.DOMAIN, match.get().rule().type());
    }

    @Test
    void shouldBlockWildcardDomain() {
        Optional<RuleMatch> match = engine.shouldBlock("http://sub.bad-domain.net/", "sub.bad-domain.net");
        assertTrue(match.isPresent());
        assertEquals(RuleType.WILDCARD, match.get().rule().type());
    }

    @Test
    void shouldBlockRegexUrl() {
        Optional<RuleMatch> match = engine.shouldBlock("https://danger.example.com/path/file", "danger.example.com");
        assertTrue(match.isPresent());
        assertEquals(RuleType.URL_REGEX, match.get().rule().type());
    }

    @Test
    void shouldAllowWhitelistedDomain() {
        Optional<RuleMatch> match = engine.shouldBlock("https://bank.trusted.com", "bank.trusted.com");
        assertTrue(match.isEmpty());
    }

    @Test
    void shouldAllowWhitelistedWildcard() {
        Optional<RuleMatch> match = engine.shouldBlock("https://media.safe.net", "media.safe.net");
        assertTrue(match.isEmpty());
    }

    @Test
    void shouldExposeWhitelistLookupForHosts() {
        assertTrue(engine.isHostWhitelisted("bank.trusted.com"));
        assertTrue(engine.isHostWhitelisted("media.safe.net"));
        assertFalse(engine.isHostWhitelisted("blocked.com"));
    }
}
