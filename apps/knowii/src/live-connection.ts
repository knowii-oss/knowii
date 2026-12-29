export interface LiveConnection {
  port: number;
  isSecure: boolean;
}

const DEFAULT_PORTS: Record<string, number> = { 'http:': 80, 'https:': 443 };

/**
 * Where the page opens its live connection (Laravel Reverb): the port and the scheme that the browser sees. An empty port is
 * the usual one of the scheme.
 *
 * WARNING: in the production image, the two settings are placeholders during the build, and the start of the container writes the real
 * ones in the built files (docker/production/entrypoint.sh). The build works out what it can: `Number(port)` or `scheme === 'https'`
 * would be the answer for the placeholder, for ever. It cannot work out a URL, so the page reads the settings. A test makes that build
 */
export function liveConnection(port: string | undefined, scheme: string | undefined): LiveConnection {
  const { port: ownPort, protocol } = addressOf(`${scheme || 'https'}://live:${port ?? ''}`);
  return { port: Number(ownPort || DEFAULT_PORTS[protocol]), isSecure: protocol === 'https:' };
}

function addressOf(address: string): URL {
  try {
    return new URL(address);
  } catch {
    return new URL('https://live');
  }
}
