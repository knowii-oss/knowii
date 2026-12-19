import { z } from 'zod';

// Zod parses without code that it compiles with the Function constructor (#1777). Without this setting, the first object
// schema runs `new Function('')` once, to see if the page allows it: the Content Security Policy allows no such code, so
// each page load gave a report of the policy, although Zod then parsed without the compiled code all the same.
// Zod reads the setting when it creates a schema: this module MUST be the first import of every entry point (main.tsx),
// before any module that creates a schema (zod-setup.spec.ts checks it).
// Reference: https://zod.dev/compile#content-security-policy
z.config({ jitless: true });
