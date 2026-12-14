/**
 * Session generation counter.
 *
 * Every confirmed authentication change (sign-in, sign-out, expiry, change
 * of user) advances the generation. Each HTTP request records the generation
 * it started in, so an authentication error from a request that belongs to
 * an earlier session (for example a mutation still in flight across
 * logout -> login as another user) can never end the newer session.
 */

let generation = 0;

const errorGenerations = new WeakMap<object, number>();

export function getSessionGeneration(): number {
  return generation;
}

export function advanceSessionGeneration(): void {
  generation += 1;
}

export function recordErrorGeneration(error: object, requestGeneration: number): void {
  errorGenerations.set(error, requestGeneration);
}

/** True unless the error is known to come from a request of an older session. */
export function isFromCurrentSession(error: unknown): boolean {
  if (typeof error !== "object" || error === null) {
    return true;
  }

  const requestGeneration = errorGenerations.get(error);

  return requestGeneration === undefined || requestGeneration === generation;
}
