package pl.tomekf1846.Agent.Proxy.rules;

import java.util.HashMap;
import java.util.Locale;
import java.util.Map;

final class DomainTrie {
    private final Node root = new Node();

    public void add(String host) {
        String normalized = normalize(host);
        if (normalized.isEmpty()) {
            return;
        }
        String[] parts = normalized.split("\\.");
        Node node = root;
        for (int i = parts.length - 1; i >= 0; i--) {
            node = node.children.computeIfAbsent(parts[i], part -> new Node());
        }
        node.terminal = true;
    }

    public boolean matches(String host) {
        String normalized = normalize(host);
        if (normalized.isEmpty()) {
            return false;
        }
        String[] parts = normalized.split("\\.");
        Node node = root;
        for (int i = parts.length - 1; i >= 0; i--) {
            node = node.children.get(parts[i]);
            if (node == null) {
                return false;
            }
            if (node.terminal) {
                return true;
            }
        }
        return node != null && node.terminal;
    }

    public void copyFrom(DomainTrie other) {
        this.root.children.clear();
        this.root.terminal = other.root.terminal;
        for (Map.Entry<String, Node> entry : other.root.children.entrySet()) {
            this.root.children.put(entry.getKey(), entry.getValue().deepCopy());
        }
    }

    private static String normalize(String host) {
        return host == null ? "" : host.trim().toLowerCase(Locale.ROOT);
    }

    private static final class Node {
        private final Map<String, Node> children = new HashMap<>();
        private boolean terminal;

        private Node deepCopy() {
            Node copy = new Node();
            copy.terminal = this.terminal;
            for (Map.Entry<String, Node> entry : children.entrySet()) {
                copy.children.put(entry.getKey(), entry.getValue().deepCopy());
            }
            return copy;
        }
    }
}
