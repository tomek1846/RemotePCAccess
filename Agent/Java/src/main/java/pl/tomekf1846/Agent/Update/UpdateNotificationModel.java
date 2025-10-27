package pl.tomekf1846.Agent.Update;

import java.util.Collections;
import java.util.List;
import java.util.Objects;

public final class UpdateNotificationModel {
    private final String targetVersion;
    private final String releaseLabel;
    private final String latestVersion;
    private final String latestReleaseLabel;
    private final List<String> changelog;
    private final boolean recommended;

    public UpdateNotificationModel(String targetVersion,
                                   String releaseLabel,
                                   String latestVersion,
                                   String latestReleaseLabel,
                                   List<String> changelog,
                                   boolean recommended) {
        this.targetVersion = Objects.requireNonNull(targetVersion, "targetVersion");
        this.releaseLabel = releaseLabel != null ? releaseLabel : "";
        this.latestVersion = latestVersion != null ? latestVersion : targetVersion;
        this.latestReleaseLabel = latestReleaseLabel != null ? latestReleaseLabel : this.releaseLabel;
        this.changelog = changelog != null ? List.copyOf(changelog) : Collections.emptyList();
        this.recommended = recommended;
    }

    public String getTargetVersion() {
        return targetVersion;
    }

    public String getReleaseLabel() {
        return releaseLabel;
    }

    public String getLatestVersion() {
        return latestVersion;
    }

    public String getLatestReleaseLabel() {
        return latestReleaseLabel;
    }

    public List<String> getChangelog() {
        return changelog;
    }

    public boolean isRecommended() {
        return recommended;
    }
}
