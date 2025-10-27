package pl.tomekf1846.Agent.Proxy.rules;

import java.net.URI;
import java.net.URISyntaxException;
import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Locale;
import java.util.Optional;
import java.util.concurrent.CopyOnWriteArrayList;
import java.util.regex.Pattern;

public final class RuleEngine {
    private final DomainTrie blockedDomains = new DomainTrie();
    private final DomainTrie whitelistDomains = new DomainTrie();
    private volatile List<Pattern> wildcardPatterns = List.of();
    private volatile List<Pattern> urlRegex = List.of();
    private volatile List<RuleDefinition> domainDefinitions = List.of();
    private volatile List<RuleDefinition> wildcardDefinitions = List.of();
    private volatile List<RuleDefinition> regexDefinitions = List.of();
    private final List<Pattern> whitelistRegex = new CopyOnWriteArrayList<>();
    private volatile BloomFilter bloomFilter;
    private volatile RuleSet activeRules = RuleSet.empty();

    public synchronized void loadRuleSet(RuleSet ruleSet) {
        DomainTrie newBlocked = new DomainTrie();
        DomainTrie newWhitelist = new DomainTrie();
        List<Pattern> wildcardList = new ArrayList<>();
        List<Pattern> regexList = new ArrayList<>();
        List<Pattern> whitelistWildcards = new ArrayList<>();
        List<RuleDefinition> domainDefs = new ArrayList<>();
        List<RuleDefinition> wildcardDefs = new ArrayList<>();
        List<RuleDefinition> regexDefs = new ArrayList<>();

        int approxEntries = Math.max(ruleSet.blocked().size(), 1);
        BloomFilter newBloom = new BloomFilter(approxEntries, 0.0001);

        for (RuleDefinition def : ruleSet.blocked()) {
            switch (def.type()) {
                case DOMAIN -> {
                    newBlocked.add(def.pattern());
                    newBloom.add(def.pattern());
                    domainDefs.add(def);
                }
                case WILDCARD -> {
                    wildcardList.add(patternFromWildcard(def.pattern()));
                    newBloom.add(def.pattern());
                    wildcardDefs.add(def);
                }
                case URL_REGEX -> {
                    regexList.add(Pattern.compile(def.pattern(), Pattern.CASE_INSENSITIVE));
                    regexDefs.add(def);
                }
            }
        }

        for (String host : ruleSet.whitelist()) {
            if (host.contains("*")) {
                whitelistWildcards.add(patternFromWildcard(host));
            } else {
                newWhitelist.add(host);
            }
        }

        blockedDomains.copyFrom(newBlocked);
        whitelistDomains.copyFrom(newWhitelist);
        this.wildcardPatterns = Collections.unmodifiableList(wildcardList);
        this.urlRegex = Collections.unmodifiableList(regexList);
        this.whitelistRegex.clear();
        this.whitelistRegex.addAll(whitelistWildcards);
        this.bloomFilter = newBloom;
        this.activeRules = ruleSet;
        this.domainDefinitions = Collections.unmodifiableList(domainDefs);
        this.wildcardDefinitions = Collections.unmodifiableList(wildcardDefs);
        this.regexDefinitions = Collections.unmodifiableList(regexDefs);
    }

    public RuleSet getActiveRules() {
        return activeRules;
    }

    public Optional<RuleMatch> shouldBlock(String url, String host) {
        if (host == null && url != null) {
            host = extractHost(url);
        }
        if (host == null) {
            return Optional.empty();
        }

        if (isWhitelisted(host, url)) {
            return Optional.empty();
        }

        String normalizedHost = host.toLowerCase(Locale.ROOT);
        if (bloomFilter != null && !bloomFilter.mightContain(normalizedHost)) {
            if (!wildcardCouldMatch(normalizedHost)) {
                return matchUrlRegex(url);
            }
        }

        if (blockedDomains.matches(normalizedHost)) {
            RuleDefinition definition = findDefinition(domainDefinitions, normalizedHost, RuleType.DOMAIN);
            return Optional.of(new RuleMatch(definition, "Domena znajduje się na liście blokad"));
        }

        for (int i = 0; i < wildcardPatterns.size(); i++) {
            Pattern wildcard = wildcardPatterns.get(i);
            if (wildcard.matcher(normalizedHost).matches()) {
                return Optional.of(new RuleMatch(wildcardDefinitions.get(i), "Host dopasowany przez wzorzec"));
            }
        }

        return matchUrlRegex(url);
    }

    public boolean isHostWhitelisted(String host) {
        if (host == null) {
            return false;
        }
        String normalizedHost = host.toLowerCase(Locale.ROOT);
        if (whitelistDomains.matches(normalizedHost)) {
            return true;
        }
        for (Pattern wildcard : whitelistRegex) {
            if (wildcard.matcher(normalizedHost).matches()) {
                return true;
            }
        }
        return false;
    }

    private Optional<RuleMatch> matchUrlRegex(String url) {
        if (url == null) {
            return Optional.empty();
        }
        for (int i = 0; i < urlRegex.size(); i++) {
            Pattern pattern = urlRegex.get(i);
            if (pattern.matcher(url).find()) {
                return Optional.of(new RuleMatch(regexDefinitions.get(i),
                        "Adres URL dopasowany przez wyrażenie regularne"));
            }
        }
        return Optional.empty();
    }

    private boolean wildcardCouldMatch(String host) {
        for (Pattern wildcard : wildcardPatterns) {
            if (wildcard.matcher(host).matches()) {
                return true;
            }
        }
        return false;
    }

    private boolean isWhitelisted(String host, String url) {
        if (host != null && isHostWhitelisted(host)) {
            return true;
        }
        if (url != null) {
            for (Pattern wildcard : whitelistRegex) {
                if (wildcard.matcher(url).matches()) {
                    return true;
                }
            }
        }
        return false;
    }

    private static String extractHost(String url) {
        try {
            URI uri = new URI(url);
            return uri.getHost();
        } catch (URISyntaxException e) {
            return null;
        }
    }

    private static Pattern patternFromWildcard(String wildcard) {
        String escaped = Pattern.quote(wildcard.toLowerCase(Locale.ROOT));
        String regex = escaped.replace("*", "\\E.*\\Q");
        return Pattern.compile("^" + regex + "$", Pattern.CASE_INSENSITIVE);
    }

    private static RuleDefinition findDefinition(List<RuleDefinition> definitions, String pattern, RuleType type) {
        for (RuleDefinition definition : definitions) {
            if (definition.pattern().equalsIgnoreCase(pattern)) {
                return definition;
            }
        }
        return new RuleDefinition(type, pattern);
    }
}
