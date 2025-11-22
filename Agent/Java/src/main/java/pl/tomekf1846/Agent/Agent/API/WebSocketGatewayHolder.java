package pl.tomekf1846.Agent.Agent.API;

import java.util.Optional;

public final class WebSocketGatewayHolder {
    private static volatile WebSocketGateway gateway;

    private WebSocketGatewayHolder() {
    }

    public static void register(WebSocketGateway gatewayInstance) {
        gateway = gatewayInstance;
    }

    public static Optional<WebSocketGateway> get() {
        return Optional.ofNullable(gateway);
    }
}
