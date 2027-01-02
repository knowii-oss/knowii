import type { ReactNode } from 'react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { FaMicrophone, FaMicrophoneSlash, FaVideo, FaVideoSlash } from 'react-icons/fa6';
import { Button, Select, cn } from '@/Components/ui';
import type { RoomDeviceKind, RoomDevices } from './room-devices';
import { ROOM_DEVICE_KINDS } from './room-devices';
import { ROOM_WORDS, problemWords, roomBrowser } from './room-words';

/**
 * The picture of a device, on and off
 */
export function DeviceIcon({ kind, on, className }: { kind: RoomDeviceKind; on: boolean; className?: string }): ReactNode {
  const Icon = kind === 'microphone' ? (on ? FaMicrophone : FaMicrophoneSlash) : on ? FaVideo : FaVideoSlash;
  return <Icon aria-hidden="true" className={className} />;
}

export const useDevices = (devices: RoomDevices) => useSyncExternalStore(devices.subscribe, devices.getState);

/**
 * The level of the microphone. It moves without a render: it reads the level for each picture of the screen
 */
function LevelBar({ devices }: { devices: RoomDevices }) {
  const bar = useRef<HTMLSpanElement>(null);
  useEffect(() => {
    let frame = 0;
    let shown = 0;
    const next = () => {
      shown = Math.max(devices.level(), shown * 0.9);
      if (bar.current) {
        bar.current.style.transform = `scaleX(${shown})`;
      }
      frame = requestAnimationFrame(next);
    };
    next();
    return () => cancelAnimationFrame(frame);
  }, [devices]);
  return (
    <span aria-hidden="true" className="block h-2 overflow-hidden rounded-full bg-overlay/15 forced-colors:border">
      <span
        ref={bar}
        className="block h-full origin-left rounded-full bg-success forced-colors:bg-[Highlight]"
        style={{ transform: 'scaleX(0)' }}
      />
    </span>
  );
}

const LOUD = 0.35;
const SILENT_AFTER_MS = 6000;

/**
 * The bar in words
 */
function LevelWords({ devices }: { devices: RoomDevices }) {
  const [heard, setHeard] = useState<'waits' | 'heard' | 'silent'>('waits');
  useEffect(() => {
    const start = Date.now();
    const timer = setInterval(() => {
      if (devices.level() > LOUD) {
        setHeard('heard');
      } else if (Date.now() - start > SILENT_AFTER_MS) {
        setHeard((now) => (now === 'heard' ? now : 'silent'));
      }
    }, 200);
    return () => clearInterval(timer);
  }, [devices]);
  return (
    <p role="status" className="text-sm">
      {heard === 'heard' ? ROOM_WORDS.heard : heard === 'silent' ? ROOM_WORDS.silent : ROOM_WORDS.say}
    </p>
  );
}

let sound: AudioContext | null = null;

/**
 * In a press: a person who hears them hears the others too. Without one, a browser that nobody pressed in plays nothing
 */
export function playNotes(pitches: readonly number[] = [523, 659, 784]): void {
  try {
    sound ??= new AudioContext();
  } catch {
    return;
  }
  const context = sound;
  void context.resume();
  pitches.forEach((pitch, at) => {
    const note = context.createOscillator();
    const volume = context.createGain();
    const start = context.currentTime + 0.05 + at * 0.35;
    note.frequency.value = pitch;
    volume.gain.setValueAtTime(0, start);
    volume.gain.linearRampToValueAtTime(0.25, start + 0.03);
    volume.gain.exponentialRampToValueAtTime(0.001, start + 0.5);
    note.connect(volume).connect(context.destination);
    note.start(start);
    note.stop(start + 0.55);
  });
}

function TestSound() {
  const [isTested, setIsTested] = useState(false);
  return (
    <div className="flex flex-col items-start gap-1">
      <Button
        variant="secondary"
        size="sm"
        className="max-md:h-11"
        onClick={() => {
          playNotes();
          setIsTested(true);
        }}
      >
        {ROOM_WORDS.testSound}
      </Button>
      <p role="status" className="text-sm empty:sr-only">
        {isTested ? ROOM_WORDS.testing : ''}
      </p>
    </div>
  );
}

export function DeviceProblemBox({ kind, devices, isAtDoor }: { kind: RoomDeviceKind; devices: RoomDevices; isAtDoor: boolean }) {
  const { problem, name, asking } = useDevices(devices)[kind];
  if (problem === null) {
    return null;
  }
  const { title, steps } = problemWords(kind, problem, name, roomBrowser());
  return (
    <div role="alert" className="flex flex-col items-start gap-2 rounded-lg border border-warning bg-warning/10 p-3 text-sm">
      <p className="font-bold wrap-anywhere">{title}</p>
      <ol className={cn('flex flex-col gap-1', steps.length > 1 && 'list-decimal pl-5')}>
        {steps.map((step) => (
          <li key={step}>{step}</li>
        ))}
      </ol>
      <div className="flex flex-wrap items-center gap-2">
        <Button variant="secondary" size="sm" className="max-md:h-11" loading={asking} onClick={() => void devices.turnOn(kind)}>
          {ROOM_WORDS.tryAgain}
        </Button>
        {isAtDoor && <span className="text-muted">{ROOM_WORDS.withoutIt}</span>}
      </div>
    </div>
  );
}

/**
 * Says "Microphone off" to a screen reader when it changes, whatever changed it: a button, a key, or a call that ended. The person can be
 * anywhere in the room then
 */
export function DeviceStates({ devices }: { devices: RoomDevices }) {
  const state = useDevices(devices);
  return ROOM_DEVICE_KINDS.map((kind) => (
    <p key={kind} role="status" className="sr-only">
      {ROOM_WORDS[kind](state[kind].on)}
    </p>
  ));
}

/**
 * The microphone and the camera of this person (#1933, rooms design 3.2): at the door, and behind "More" in the room. The browser is
 * asked only after a press. A refusal says what to do in this browser
 */
export function DeviceControls({
  devices,
  isAtDoor,
  hasCamera = true,
}: {
  devices: RoomDevices;
  isAtDoor: boolean;
  /**
   * False: this person stopped the pictures, and the camera stays off
   */
  hasCamera?: boolean;
}) {
  const state = useDevices(devices);
  const isAsking = state.microphone.asking || state.camera.asking;
  return (
    <div className="flex flex-col gap-3">
      {/* Two in a row where both have room for their longest word */}
      <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,8rem),1fr))] gap-2">
        {ROOM_DEVICE_KINDS.filter((kind) => hasCamera || kind !== 'camera').map((kind) => {
          const { on, asking } = state[kind];
          const use = kind === 'microphone' ? ROOM_WORDS.useMicrophone : ROOM_WORDS.useCamera;
          return (
            <button
              key={kind}
              type="button"
              aria-busy={asking || undefined}
              // A second press while the browser gives the device takes the first one back
              onClick={() => (on || asking ? devices.turnOff(kind, { keepsOpen: !isAtDoor }) : void devices.turnOn(kind))}
              className={cn(
                'flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-lg border px-2 py-1.5 text-sm leading-5 font-bold transition-colors',
                on ? 'border-success bg-success/10 hover:bg-success/20' : 'border-border-strong bg-overlay/5 hover:bg-overlay/10',
              )}
            >
              <DeviceIcon kind={kind} on={on} className={cn('size-5 shrink-0', on ? 'text-success' : 'text-muted')} />
              <span>{on ? ROOM_WORDS[kind](true) : use}</span>
            </button>
          );
        })}
      </div>
      {/* The door says it with "You go in with". The dialog of the room hides what is behind it */}
      {!isAtDoor && <DeviceStates devices={devices} />}
      <p role="status" className="text-sm font-bold empty:sr-only">
        {isAsking ? ROOM_WORDS.asking : ''}
      </p>
      {state.microphone.on && (
        <div className="flex flex-col gap-1.5">
          <LevelBar devices={devices} />
          {state.microphone.held ? (
            <p role="status" className="text-sm">
              {ROOM_WORDS.held}
            </p>
          ) : (
            <LevelWords key={state.microphone.chosen} devices={devices} />
          )}
        </div>
      )}
      {ROOM_DEVICE_KINDS.map((kind) => (
        <DeviceProblemBox key={kind} {...{ kind, devices, isAtDoor }} />
      ))}
      <TestSound />
      {ROOM_DEVICE_KINDS.some((kind) => state[kind].choices.length > 1) && (
        <details>
          <summary className="min-h-11 cursor-pointer content-center text-sm font-bold underline underline-offset-2 md:min-h-0">
            {ROOM_WORDS.chooseOther}
          </summary>
          <div className="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
            {ROOM_DEVICE_KINDS.filter((kind) => state[kind].choices.length > 0).map((kind) => (
              <div key={kind} className="min-w-0">
                <label htmlFor={`room-${kind}`} className="mb-1 block text-sm font-bold">
                  {kind === 'microphone' ? ROOM_WORDS.chooseMicrophone : ROOM_WORDS.chooseCamera}
                </label>
                <Select
                  id={`room-${kind}`}
                  options={state[kind].choices.map((one) => ({ value: one.id, label: one.label }))}
                  value={state[kind].chosen}
                  // Nobody hears it at the door. In the room, a device that is off stays off
                  onChange={(id) => (isAtDoor ? void devices.turnOn(kind, id) : devices.choose(kind, id))}
                />
              </div>
            ))}
          </div>
        </details>
      )}
    </div>
  );
}

/**
 * The own picture is a mirror, as people expect it. The others see it the right way round
 */
export function OwnPicture({ devices }: { devices: RoomDevices }) {
  const { track } = useDevices(devices).camera;
  const element = useRef<HTMLVideoElement>(null);
  useEffect(() => {
    const video = element.current;
    if (!video || !track) {
      return;
    }
    video.srcObject = new MediaStream([track]);
    // A phone asks for it, and refuses it while the page is hidden
    void video.play().catch(() => undefined);
    return () => {
      video.srcObject = null;
    };
  }, [track]);
  return (
    <video ref={element} autoPlay muted playsInline aria-label={ROOM_WORDS.yourPicture} className="size-full -scale-x-100 object-cover" />
  );
}
