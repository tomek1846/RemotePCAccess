package pl.tomekf1846.Agent.Panel;

import java.io.IOException;
import java.io.ObjectInputStream;
import java.io.ObjectOutputStream;
import java.io.Serializable;
import java.net.CookieStore;
import java.net.HttpCookie;
import java.net.URI;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardOpenOption;
import java.time.Instant;
import java.util.ArrayList;
import java.util.Collection;
import java.util.Collections;
import java.util.Iterator;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Objects;
import java.util.Set;

/**
 * Cookie store that persists cookies on disk so that the embedded browser keeps
 * the session between application restarts. The implementation is deliberately
 * simple and optimised for the single threaded access patterns of the admin
 * panel.
 */
final class PersistentCookieStore implements CookieStore {
    private final Path storageFile;
    private final List<HttpCookie> cookieJar = new ArrayList<>();

    PersistentCookieStore(Path storageFile) {
        this.storageFile = Objects.requireNonNull(storageFile, "storageFile");
        loadFromDisk();
    }

    @Override
    public synchronized void add(URI uri, HttpCookie cookie) {
        if (cookie == null) {
            return;
        }
        HttpCookie normalized = (HttpCookie) cookie.clone();
        if (normalized.getDomain() == null && uri != null) {
            String host = uri.getHost();
            if (host != null) {
                normalized.setDomain(host);
            }
        }
        removeMatching(normalized);
        cookieJar.add(normalized);
        persist();
    }

    @Override
    public synchronized List<HttpCookie> get(URI uri) {
        cleanExpired();
        if (uri == null) {
            return Collections.unmodifiableList(new ArrayList<>(cookieJar));
        }
        String host = uri.getHost();
        String path = uri.getPath();
        if (path == null || path.isBlank()) {
            path = "/";
        }
        List<HttpCookie> result = new ArrayList<>();
        for (HttpCookie cookie : cookieJar) {
            if (domainMatches(cookie, host) && pathMatches(cookie, path)) {
                result.add(cookie);
            }
        }
        return Collections.unmodifiableList(result);
    }

    @Override
    public synchronized List<HttpCookie> getCookies() {
        cleanExpired();
        return Collections.unmodifiableList(new ArrayList<>(cookieJar));
    }

    @Override
    public synchronized List<URI> getURIs() {
        cleanExpired();
        Set<URI> uris = new LinkedHashSet<>();
        for (HttpCookie cookie : cookieJar) {
            String domain = cookie.getDomain();
            if (domain == null || domain.isBlank()) {
                continue;
            }
            try {
                uris.add(new URI("https://" + domain));
            } catch (Exception ignored) {
            }
        }
        return Collections.unmodifiableList(new ArrayList<>(uris));
    }

    @Override
    public synchronized boolean remove(URI uri, HttpCookie cookie) {
        if (cookie == null) {
            return false;
        }
        boolean removed = removeMatching(cookie);
        if (removed) {
            persist();
        }
        return removed;
    }

    @Override
    public synchronized boolean removeAll() {
        if (cookieJar.isEmpty()) {
            return false;
        }
        cookieJar.clear();
        persist();
        try {
            Files.deleteIfExists(storageFile);
        } catch (IOException ignored) {
        }
        return true;
    }

    private boolean removeMatching(HttpCookie cookie) {
        boolean removed = false;
        Iterator<HttpCookie> iterator = cookieJar.iterator();
        while (iterator.hasNext()) {
            HttpCookie existing = iterator.next();
            if (equivalent(existing, cookie)) {
                iterator.remove();
                removed = true;
            }
        }
        return removed;
    }

    private void cleanExpired() {
        boolean removedAny = false;
        Iterator<HttpCookie> iterator = cookieJar.iterator();
        while (iterator.hasNext()) {
            HttpCookie cookie = iterator.next();
            if (cookie.hasExpired()) {
                iterator.remove();
                removedAny = true;
            }
        }
        if (removedAny) {
            persist();
        }
    }

    private boolean equivalent(HttpCookie a, HttpCookie b) {
        if (a == b) {
            return true;
        }
        if (a == null || b == null) {
            return false;
        }
        return Objects.equals(normalize(a.getName()), normalize(b.getName()))
                && Objects.equals(normalize(a.getDomain()), normalize(b.getDomain()))
                && Objects.equals(normalizePath(a.getPath()), normalizePath(b.getPath()))
                && a.getSecure() == b.getSecure();
    }

    private String normalize(String value) {
        return value == null ? null : value.trim().toLowerCase(Locale.ROOT);
    }

    private String normalizePath(String path) {
        if (path == null || path.isBlank()) {
            return "/";
        }
        if (!path.startsWith("/")) {
            return "/" + path;
        }
        return path;
    }

    private boolean domainMatches(HttpCookie cookie, String host) {
        if (host == null || host.isBlank()) {
            return false;
        }
        String domain = cookie.getDomain();
        if (domain == null || domain.isBlank()) {
            return host != null;
        }
        String normalizedDomain = domain.trim().toLowerCase(Locale.ROOT);
        String hostLower = host.toLowerCase(Locale.ROOT);
        if (hostLower.equals(normalizedDomain)) {
            return true;
        }
        String candidate = normalizedDomain.startsWith(".") ? normalizedDomain : "." + normalizedDomain;
        return HttpCookie.domainMatches(candidate, hostLower) || HttpCookie.domainMatches(normalizedDomain, hostLower);
    }

    private boolean pathMatches(HttpCookie cookie, String requestPath) {
        String cookiePath = normalizePath(cookie.getPath());
        return requestPath.startsWith(cookiePath);
    }

    private void persist() {
        try {
            Files.createDirectories(storageFile.getParent());
        } catch (IOException e) {
            System.err.println("[Panel] Nie udało się utworzyć katalogu na plik cookie: " + e.getMessage());
            return;
        }
        List<SerializableHttpCookie> serializable = new ArrayList<>(cookieJar.size());
        Instant now = Instant.now();
        for (HttpCookie cookie : cookieJar) {
            serializable.add(new SerializableHttpCookie(cookie, now));
        }
        try (ObjectOutputStream out = new ObjectOutputStream(Files.newOutputStream(
                storageFile,
                StandardOpenOption.CREATE,
                StandardOpenOption.TRUNCATE_EXISTING,
                StandardOpenOption.WRITE
        ))) {
            out.writeObject(serializable);
        } catch (IOException e) {
            System.err.println("[Panel] Nie udało się zapisać pliku cookie: " + e.getMessage());
        }
    }

    private void loadFromDisk() {
        if (!Files.exists(storageFile)) {
            return;
        }
        try (ObjectInputStream in = new ObjectInputStream(Files.newInputStream(storageFile))) {
            Object object = in.readObject();
            if (object instanceof Collection<?> collection) {
                Instant now = Instant.now();
                for (Object element : collection) {
                    if (element instanceof SerializableHttpCookie serializable) {
                        HttpCookie cookie = serializable.toHttpCookie(now);
                        if (cookie != null && !cookie.hasExpired()) {
                            cookieJar.add(cookie);
                        }
                    }
                }
            }
        } catch (IOException | ClassNotFoundException e) {
            System.err.println("[Panel] Nie udało się wczytać zapisanych ciasteczek: " + e.getMessage());
        }
        cleanExpired();
    }

    private static final class SerializableHttpCookie implements Serializable {
        private static final long serialVersionUID = 1L;
        private final String name;
        private final String value;
        private final String domain;
        private final String path;
        private final long maxAge;
        private final boolean secure;
        private final boolean httpOnly;
        private final long whenStored;

        SerializableHttpCookie(HttpCookie cookie, Instant now) {
            this.name = cookie.getName();
            this.value = cookie.getValue();
            this.domain = cookie.getDomain();
            this.path = cookie.getPath();
            this.maxAge = cookie.getMaxAge();
            this.secure = cookie.getSecure();
            this.httpOnly = cookie.isHttpOnly();
            this.whenStored = now.getEpochSecond();
        }

        HttpCookie toHttpCookie(Instant now) {
            HttpCookie cookie = new HttpCookie(name, value);
            if (domain != null) {
                cookie.setDomain(domain);
            }
            if (path != null) {
                cookie.setPath(path);
            }
            cookie.setSecure(secure);
            cookie.setHttpOnly(httpOnly);
            if (maxAge >= 0) {
                long elapsed = Math.max(0, now.getEpochSecond() - whenStored);
                long remaining = maxAge - elapsed;
                if (remaining <= 0) {
                    return null;
                }
                cookie.setMaxAge(remaining);
            } else {
                cookie.setMaxAge(-1);
            }
            return cookie;
        }
    }
}
