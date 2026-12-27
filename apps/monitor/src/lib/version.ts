const REPO = 'https://github.com/BKPepe/monitoring';

/**
 * The GitHub link for a build version string ("0.1.0 (abc1234)").
 *
 * The version links to the exact commit - one click from a running install
 * tells precisely what is deployed. Shared by the app footer and the public
 * page footer, so the two cannot drift in how they parse the hash.
 */
export function versionCommitUrl(version: string): string {
  const hash = version.match(/\(([0-9a-f]{7,40})\)/)?.[1];
  return hash ? `${REPO}/commit/${hash}` : REPO;
}

/** What a release brought, and its package. The server lets only a plain version through as a tag. */
export function releaseUrls(tag: string): { notes: string; zip: string } {
  return {
    notes: `${REPO}/releases/tag/${tag}`,
    zip: `${REPO}/releases/download/${tag}/bloodkings-monitoring.zip`,
  };
}
