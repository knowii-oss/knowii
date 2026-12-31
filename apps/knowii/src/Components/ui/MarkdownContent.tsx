import { useEffect, useRef, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import type { PageVideo } from '@knowii/common';
import { cn } from './cn';
import type { ViewerImage } from './ImageViewer';
import { ImageViewer } from './ImageViewer';
import type { ToolkitVideoRenderer } from './ToolkitContext';
import { useToolkit } from './ToolkitContext';

export interface MarkdownContentProps {
  /**
   * HTML rendered by the server from Markdown (App\Support\Markdown): raw HTML from members is escaped there.
   * Never pass HTML from another source.
   */
  html: string;
  className?: string;
  id?: string;
  /**
   * The player of the videos of this content only. Default: the video renderer of the ToolkitProvider (the
   * click-to-load VideoPlayer in the application)
   */
  videoRenderer?: ToolkitVideoRenderer;
}

const VIDEO_PROVIDERS: Record<string, PageVideo['provider']> = { youtube: 'youtube', vimeo: 'vimeo' };
const PROVIDER_NAMES: Record<PageVideo['provider'], string> = { youtube: 'YouTube', vimeo: 'Vimeo' };

/**
 * The video of a block that the server marked (#1206, ADR 0031), or null when an attribute is missing
 */
export function videoOfBlock(block: HTMLElement): PageVideo | null {
  const provider = VIDEO_PROVIDERS[block.dataset['videoProvider'] ?? ''];
  const id = block.dataset['videoId'];
  const url = block.dataset['videoUrl'];
  const embedUrl = block.dataset['videoEmbedUrl'];
  return provider && id && url && embedUrl ? { provider, id, url, embed_url: embedUrl } : null;
}

/**
 * The images of the gallery of a link that the server marked (#1207, ADR 0039), and the position of the image of
 * that link. Null when the link is not an image of a gallery.
 */
export function galleryOfLink(link: Element | null): { images: ViewerImage[]; index: number } | null {
  const gallery = link?.closest('.image-gallery');
  if (!link || !gallery) {
    return null;
  }
  const links = Array.from(gallery.querySelectorAll<HTMLAnchorElement>('a.image-gallery-item'));
  const index = links.findIndex((item) => item === link);
  if (index < 0) {
    return null;
  }
  return {
    index,
    images: links.map((item) => ({ src: item.getAttribute('href') ?? '', alt: item.querySelector('img')?.getAttribute('alt') ?? '' })),
  };
}

/**
 * Shows member content (posts, comments, messages) with the typography of the theme. A video link alone on its line
 * becomes the video of the toolkit: in the application, the click-to-load player (#1206), which loads nothing from
 * YouTube or Vimeo before the member presses Play; without a ToolkitProvider, a plain link to the video.
 * An image of a gallery opens in the viewer (#1207): the server writes each image as a link to its file, the grid
 * is CSS only (styles.css), and this component holds the one viewer of its content.
 */
export function MarkdownContent({ html, className, id, videoRenderer }: MarkdownContentProps) {
  const toolkit = useToolkit();
  const renderVideo = videoRenderer ?? toolkit.videoRenderer;
  const container = useRef<HTMLDivElement>(null);
  // The players of the videos: each one is a root of its own, which does not see the context of the page, so the
  // renderer of the toolkit comes from here
  const renderVideoRef = useRef(renderVideo);
  const players = useRef<{ root: Root; video: PageVideo; title: string }[]>([]);
  const [viewer, setViewer] = useState<{ images: ViewerImage[]; index: number; open: boolean }>({ images: [], index: 0, open: false });

  useEffect(() => {
    const element = container.current;
    if (!element) {
      return;
    }
    // One listener for every gallery of the content. Enter on a link is a click too
    const onClick = (event: MouseEvent) => {
      // A click with a modifier key opens the file in a new tab or a new window: the browser keeps it
      if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
        return;
      }
      const target = event.target;
      const found = galleryOfLink(target instanceof Element ? target.closest('a.image-gallery-item') : null);
      if (found) {
        event.preventDefault();
        setViewer({ ...found, open: true });
      }
    };
    element.addEventListener('click', onClick);
    return () => element.removeEventListener('click', onClick);
  }, []);

  // Another renderer renders the players that are there again (before the effect of the HTML, which uses it)
  useEffect(() => {
    renderVideoRef.current = renderVideo;
    players.current.forEach(({ root, video, title }) => root.render(renderVideo(video, title)));
  }, [renderVideo]);

  useEffect(() => {
    const element = container.current;
    if (!element) {
      return;
    }
    const built: { root: Root; video: PageVideo; title: string }[] = [];
    element.querySelectorAll<HTMLElement>('div.video-embed').forEach((block) => {
      const video = videoOfBlock(block);
      if (!video) {
        return;
      }
      // The link inside the block is the fallback without JavaScript: the player replaces it
      block.replaceChildren();
      const root = createRoot(block);
      const title = `${PROVIDER_NAMES[video.provider]} video`;
      root.render(renderVideoRef.current(video, title));
      built.push({ root, video, title });
    });
    players.current = built;
    return () => {
      players.current = [];
      // Unmount after the current render: React refuses to unmount a root while it renders
      queueMicrotask(() => built.forEach(({ root }) => root.unmount()));
    };
  }, [html]);

  return (
    <>
      <div
        ref={container}
        id={id}
        // The direction of the text of the member. The code reads from the left in every language
        dir="auto"
        className={cn(
          'prose max-w-none text-primary dark:prose-invert',
          // A long address, a long line of code or a wide table stays in its place: the page is never wider than the window
          'break-words prose-pre:overflow-x-auto prose-table:block prose-table:overflow-x-auto',
          'prose-a:text-secondary-text prose-a:underline-offset-2 prose-code:before:content-none prose-code:after:content-none',
          // The typography has no style for the lowest levels: a text with a main title uses them (ADR 0013, point 7)
          'prose-h5:mt-6 prose-h5:mb-2 prose-h5:font-semibold prose-h6:mt-6 prose-h6:mb-2 prose-h6:font-semibold',
          'prose-pre:text-left prose-pre:[direction:ltr] prose-img:rounded-lg [&_.video-embed]:my-4 [&_.video-embed]:max-w-2xl',
          className,
        )}
        // Safe: the server renders the Markdown with raw HTML escaped and unsafe links removed (ADR 0013)
        dangerouslySetInnerHTML={{ __html: html }}
      />
      <ImageViewer
        open={viewer.open}
        images={viewer.images}
        index={viewer.index}
        onIndexChange={(index) => setViewer((current) => ({ ...current, index }))}
        // The images stay while the viewer fades out
        onClose={() => setViewer((current) => ({ ...current, open: false }))}
      />
    </>
  );
}
