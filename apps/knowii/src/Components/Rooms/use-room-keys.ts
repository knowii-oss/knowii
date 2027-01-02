import { useEffect, useRef } from 'react';
import type { RoomDeviceKind, RoomDevices } from './room-devices';

const HOLD_MS = 250;

// In a text, a Mac deletes with Ctrl+D and goes to the end of the line with Ctrl+E
const isMac = (): boolean => /\bMac OS X\b/.test(navigator.userAgent);

export const isTyping = (target: EventTarget | null): boolean =>
  target instanceof HTMLElement && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));

/**
 * A dialog over the room has the space bar for its buttons. The room is a dialog too, and the large view of a shared screen is a part of it
 */
const isInDialog = (target: EventTarget | null): boolean => {
  const dialog = target instanceof Element ? target.closest('[role=dialog]:not([data-room-view])') : null;
  return dialog !== null && dialog.querySelector('#room-title') === null;
};

/**
 * The keys of a live room (#1933, rooms design 13): Ctrl+D for the microphone, Ctrl+E for the camera, and the space bar to speak
 * while it is held. No single letter, and no Ctrl+Alt: many keyboards write with it
 */
export function useRoomKeys(devices: RoomDevices, isOn: boolean, onToggle: (kind: RoomDeviceKind) => void): void {
  const toggle = useRef(onToggle);
  useEffect(() => {
    toggle.current = onToggle;
  });
  useEffect(() => {
    if (!isOn) {
      return;
    }
    let timer: ReturnType<typeof setTimeout> | undefined;
    let isSpeaking = false;
    const stopSpeaking = (): boolean => {
      clearTimeout(timer);
      const was = isSpeaking;
      isSpeaking = false;
      if (was) {
        devices.turnOff('microphone', { keepsOpen: true, isChoice: false });
      }
      return was;
    };
    const down = (event: KeyboardEvent) => {
      // A field, a menu or a list used the key: Ctrl+E is code in a message, and the space bar opens a list, without an end when it was
      // Enter that opened it (`Select`)
      if (event.defaultPrevented) {
        return;
      }
      const key = event.key.toLowerCase();
      if (event.ctrlKey && !event.altKey && !event.shiftKey && !event.metaKey && (key === 'd' || key === 'e')) {
        if (isMac() && isTyping(event.target)) {
          return;
        }
        event.preventDefault();
        if (!event.repeat) {
          toggle.current(key === 'd' ? 'microphone' : 'camera');
        }
        return;
      }
      if (event.key !== ' ' || event.ctrlKey || event.altKey || event.metaKey || isTyping(event.target) || isInDialog(event.target)) {
        return;
      }
      if (event.repeat) {
        // The page does not scroll while the key is held
        event.preventDefault();
        return;
      }
      if (!devices.getState().microphone.on) {
        // A short press on a button is a press. Held, it is speech
        clearTimeout(timer);
        timer = setTimeout(() => {
          isSpeaking = true;
          void devices.turnOn('microphone', undefined, { isChoice: false });
        }, HOLD_MS);
      }
    };
    const up = (event: KeyboardEvent) => {
      if (event.key === ' ' && stopSpeaking()) {
        // The button that has the focus is not pressed
        event.preventDefault();
      }
    };
    // Another window gets the end of the press
    const away = () => void stopSpeaking();
    window.addEventListener('keydown', down);
    window.addEventListener('keyup', up);
    window.addEventListener('blur', away);
    return () => {
      stopSpeaking();
      window.removeEventListener('keydown', down);
      window.removeEventListener('keyup', up);
      window.removeEventListener('blur', away);
    };
  }, [devices, isOn]);
}
