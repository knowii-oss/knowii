const MB = 1024 * 1024;
const GB = 1024 * MB;

const short = (value: number): string => value.toFixed(value >= 100 ? 0 : 1);

/**
 * A size in the words of the storage pages: "3.0 GB", "48.2 MB", "640 KB", one digit after the point below 100 (#1909).
 * WARNING: aligned with ByteSizes::inWords (ByteSizes.php)
 */
export function bytesInWords(bytes: number): string {
  if (bytes >= GB) {
    return `${short(bytes / GB)} GB`;
  }
  return bytes >= MB ? `${short(bytes / MB)} MB` : `${Math.max(bytes > 0 ? 1 : 0, Math.round(bytes / 1024))} KB`;
}

/**
 * A limit: "10 GB" when it is a whole number, as the operator wrote it. WARNING: aligned with ByteSizes::limitInWords
 */
export function limitInWords(bytes: number): string {
  return bytes % GB === 0 ? `${bytes / GB} GB` : bytesInWords(bytes);
}
