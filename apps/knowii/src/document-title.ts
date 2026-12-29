/**
 * The title of the tab: the name of the page, then the name of the site. A page without a name of its own, the home page of the
 * site, has the name of the site alone (#1580)
 */
export const documentTitle = (page: string, site: string): string => (page === '' ? site : `${page} - ${site}`);
