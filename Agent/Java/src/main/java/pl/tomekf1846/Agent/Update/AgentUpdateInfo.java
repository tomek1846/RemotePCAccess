package pl.tomekf1846.Agent.Update;

import java.util.Collections;
import java.util.List;

public final class AgentUpdateInfo {
    private final boolean success;
    private final boolean updateAvailable;
    private final boolean forceNotification;
    private final boolean recommended;
    private final String latestVersion;
    private final String releaseLabel;
    private final String latestReleaseLabel;
    private final List<String> changelog;
    private final String downloadUrl;

    public AgentUpdateInfo(boolean success,
                           boolean updateAvailable,
                           boolean forceNotification,
                           boolean recommended,
                           String latestVersion,
                           String releaseLabel,
                           String latestReleaseLabel,
                           List<String> changelog,
                           String downloadUrl) {
        this.success = success;
        this.updateAvailable = updateAvailable;
        this.forceNotification = forceNotification;
        this.recommended = recommended;
        this.latestVersion = latestVersion;
        this.releaseLabel = releaseLabel;
        this.latestReleaseLabel = latestReleaseLabel;
        this.changelog = changelog != null ? List.copyOf(changelog) : Collections.emptyList();
        this.downloadUrl = downloadUrl;
    }

    public boolean isSuccess() {
        return success;
    }

    public boolean isUpdateAvailable() {
        return updateAvailable;
    }

    public boolean isForceNotification() {
        return forceNotification;
    }

    public boolean isRecommended() {
        return recommended;
    }

    public String getLatestVersion() {
        return latestVersion;
    }

    public String getReleaseLabel() {
        return releaseLabel;
    }

    public String getLatestReleaseLabel() {
        return latestReleaseLabel;
    }

    public List<String> getChangelog() {
        return changelog;
    }

    public String getDownloadUrl() {
        return downloadUrl;
    }
}
