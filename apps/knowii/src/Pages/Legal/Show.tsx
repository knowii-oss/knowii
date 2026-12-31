import { MarkdownContent } from '@/Components/ui';
import SiteLayout from '@/Layouts/SiteLayout';

export interface LegalPageProps {
  title: string;
  /**
   * Date of the last change (YYYY-MM-DD), from the front matter of the Markdown file
   */
  updated: string | null;
  /**
   * True while the owner of the instance has not approved the text
   */
  draft: boolean;
  /**
   * HTML rendered on the server from the Markdown file (App\Support\LegalPages, ADR 0013)
   */
  html: string;
}

/**
 * Every legal page (privacy policy, terms of service, imprint, DPA, content policy) uses this page (#904).
 */
export default function LegalPage({ title, updated, draft, html }: LegalPageProps) {
  return (
    <SiteLayout title={title}>
      <article className="readable-width mx-auto mt-6 w-full rounded-xl border border-border bg-surface p-6 md:p-8 large-text:px-[12px]">
        {draft && (
          <p role="note" className="mb-6 rounded-lg border border-warning bg-warning/10 p-3 text-sm text-primary">
            Draft: this text is not final yet. It can change before it applies.
          </p>
        )}
        {updated && (
          <p className="mb-4 text-sm text-muted">
            Last updated: <time dateTime={updated}>{updated}</time>
          </p>
        )}
        <MarkdownContent
          html={html}
          className="prose-h1:text-2xl prose-h1:leading-7 prose-h1:font-extrabold prose-h1:tracking-tight sm:prose-h1:text-3xl sm:prose-h1:leading-9 prose-table:text-sm [&_table]:block [&_table]:overflow-x-auto"
        />
      </article>
    </SiteLayout>
  );
}
