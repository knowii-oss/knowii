// The network of one person in the contract of the live room (#1934): a relay between their browser and the media server, so that one
// person can lose the line alone. The page leads its connections here (apps/knowii/src/test-utils/room-person-page.ts).
//
// `off`: each connection breaks, and a new one too, as when the network of a device is turned off. `silent`: no packet passes and nothing
// closes, as in a tunnel. `on`: everything passes, also what waited in a connection that did not close.
import { createSocket } from 'node:dgram';
import { connect, createServer } from 'node:net';

const HOST = '127.0.0.1';

export async function openLine({ signal, tcp, udp }) {
  let state = 'on';
  const pairs = new Set();
  const waiting = new Set();
  const closes = [];

  const passTcp = (to) =>
    new Promise((done, fail) => {
      const server = createServer({ pauseOnConnect: true }, (near) => {
        near.on('error', () => undefined);
        if (state === 'off') {
          near.destroy();
          return;
        }
        const begins = () => {
          const far = connect(to, HOST);
          const pair = [near, far];
          pairs.add(pair);
          const ends = () => {
            pairs.delete(pair);
            pair.forEach((one) => one.destroy());
          };
          pair.forEach((one) => one.on('error', ends).on('close', ends));
          near.on('data', (data) => far.write(data));
          far.on('data', (data) => near.write(data));
          near.resume();
        };
        if (state === 'silent') {
          waiting.add(begins);
          near.once('close', () => waiting.delete(begins));
        } else {
          begins();
        }
      });
      closes.push(() => server.close());
      server.once('error', fail).listen(0, HOST, () => done(server.address().port));
    });

  const passUdp = (to) =>
    new Promise((done, fail) => {
      const near = createSocket('udp4');
      const ways = new Map();
      near.on('message', (data, { address, port }) => {
        if (state !== 'on') {
          return;
        }
        const key = `${address}:${port}`;
        let far = ways.get(key);
        if (far === undefined) {
          far = createSocket('udp4');
          far.on('error', () => undefined).on('message', (answer) => state === 'on' && near.send(answer, port, address));
          ways.set(key, far);
        }
        far.send(data, to, HOST);
      });
      closes.push(() => [near, ...ways.values()].forEach((one) => one.close()));
      near.once('error', fail).bind(0, HOST, () => done(near.address().port));
    });

  const ports = { signal: await passTcp(signal), tcp: await passTcp(tcp), udp: await passUdp(udp) };
  const gives = (next) => {
    state = next;
    if (state === 'off') {
      [...pairs].flat().forEach((one) => one.destroy());
    } else {
      [...pairs].flat().forEach((one) => (state === 'silent' ? one.pause() : one.resume()));
    }
    if (state === 'on') {
      const all = [...waiting];
      waiting.clear();
      all.forEach((begins) => begins());
    }
  };
  return {
    ports,
    gives,
    close: () => {
      gives('off');
      closes.forEach((one) => one());
    },
  };
}
