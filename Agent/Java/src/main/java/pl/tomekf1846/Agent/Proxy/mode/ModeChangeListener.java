package pl.tomekf1846.Agent.Proxy.mode;

import pl.tomekf1846.Agent.Proxy.FilterMode;

@FunctionalInterface
public interface ModeChangeListener {
    void onModeChanged(FilterMode newMode);
}
