import { useState } from 'react';
import { cn } from './cn';

export type AvatarSize = 'sm' | 'md' | 'lg' | 'xl';

const sizeClasses: Record<AvatarSize, string> = {
  sm: 'size-8 text-xs',
  md: 'size-10 text-sm',
  lg: 'size-12 text-base',
  xl: 'size-20 text-2xl',
};

const SIGNS = new Intl.Segmenter();

/**
 * The first letter or digit of a word, or its first sign when it has none. Always whole: an emoji or a flag has several parts
 */
function initialOf(word: string): string {
  const signs = Array.from(SIGNS.segment(word), ({ segment }) => segment);
  return signs.find((sign) => /^[\p{L}\p{N}]/u.test(sign)) ?? signs[0] ?? '';
}

/**
 * Up to two initials: "Ada Lovelace" gives "AL", "ada" gives "A"
 */
export function getInitials(name: string | null | undefined): string {
  const words = (name ?? '').trim().split(/\s+/).filter(Boolean);
  if (words.length === 0) {
    return '?';
  }
  const first = initialOf(words[0] ?? '');
  const last = words.length > 1 ? initialOf(words[words.length - 1] ?? '') : '';
  return `${first}${last}`.toUpperCase();
}

interface AvatarProps {
  name: string | null | undefined;
  imageUrl?: string | null | undefined;
  size?: AvatarSize;
  className?: string;
}

/**
 * Round picture of a person, with initials when there is no image or when the image cannot load: one neutral color for
 * everybody, because a color says something and a person without a picture has nothing to say with it (#1602). Decorative:
 * the name must be given in text nearby or through the accessible name of the parent control.
 */
export function Avatar({ name, imageUrl, size = 'md', className }: AvatarProps) {
  // The address of the picture that could not load (#1651): the initials show in its place, until the address changes
  const [failedUrl, setFailedUrl] = useState<string | null>(null);

  return (
    <span
      aria-hidden="true"
      className={cn(
        'inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full bg-avatar font-bold text-avatar-text select-none',
        // Forced colors show no fill
        'forced-colors:border',
        sizeClasses[size],
        className,
      )}
    >
      {imageUrl && imageUrl !== failedUrl ? (
        <img src={imageUrl} alt="" className="size-full object-cover" onError={() => setFailedUrl(imageUrl)} />
      ) : (
        getInitials(name)
      )}
    </span>
  );
}
