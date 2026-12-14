import {
  AxiosError,
  AxiosHeaders,
  type AxiosAdapter,
  type InternalAxiosRequestConfig,
} from "axios";

import { apiClient, backendClient } from "@/lib/api-client";

export interface MockResponse {
  status: number;
  data?: unknown;
  headers?: Record<string, string>;
}

type Handler = (config: InternalAxiosRequestConfig) => MockResponse | Error;

export interface RecordedRequest {
  method: string;
  url: string;
  config: InternalAxiosRequestConfig;
}

/**
 * Replaces the Axios adapter on both real clients so requests are captured
 * with their full resolved configuration and answered by `handler`.
 */
export function mockHttp(handler: Handler) {
  const requests: RecordedRequest[] = [];

  const adapter: AxiosAdapter = async (config) => {
    const url = `${config.baseURL ?? ""}${config.url ?? ""}`;
    requests.push({ method: (config.method ?? "get").toUpperCase(), url, config });

    const result = handler(config);

    if (result instanceof Error) {
      throw result;
    }

    const response = {
      data: result.data,
      status: result.status,
      statusText: String(result.status),
      headers: new AxiosHeaders(result.headers ?? {}),
      config,
      request: {},
    };

    if (result.status >= 400) {
      throw new AxiosError(
        `Request failed with status code ${result.status}`,
        AxiosError.ERR_BAD_RESPONSE,
        config,
        {},
        response,
      );
    }

    return response;
  };

  const previous = [apiClient.defaults.adapter, backendClient.defaults.adapter] as const;
  apiClient.defaults.adapter = adapter;
  backendClient.defaults.adapter = adapter;

  return {
    requests,
    restore() {
      apiClient.defaults.adapter = previous[0];
      backendClient.defaults.adapter = previous[1];
    },
  };
}

export function networkError(config: InternalAxiosRequestConfig): Error {
  return new AxiosError("Network Error", AxiosError.ERR_NETWORK, config, {});
}
