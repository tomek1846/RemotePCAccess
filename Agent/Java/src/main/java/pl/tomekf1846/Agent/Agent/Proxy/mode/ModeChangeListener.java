package pl.tomekf1846.Agent.Agent.Proxy.mode;

import pl.tomekf1846.Agent.Agent.Proxy.FilterMode;

@FunctionalInterface
public interface ModeChangeListener {
    void onModeChanged(FilterMode newMode);
}
