export type ApiValidationErrors = Record<string, string[]>;

export interface ApiErrorDetails {
  code: string;
  fields: ApiValidationErrors | null;
}

export interface ApiSuccessResponse<T = unknown, M = Record<string, unknown>> {
  success: true;
  message: string;
  data: T;
  meta: M | null;
  errors: null;
  request_id: string;
}

export interface ApiErrorResponse {
  success: false;
  message: string;
  data: null;
  meta: null;
  errors: ApiErrorDetails;
  request_id: string;
}

export type ApiResponse<T = unknown, M = Record<string, unknown>> =
  ApiSuccessResponse<T, M> | ApiErrorResponse;

export interface PaginationMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
  from: number | null;
  to: number | null;
  has_more_pages: boolean;
}

export interface PaginatedMeta {
  pagination: PaginationMeta;
}

export type PaginatedResponse<T> = ApiSuccessResponse<T[], PaginatedMeta>;

export interface PaginationParams {
  page?: number;
  per_page?: number;
}

export interface HealthData {
  status: "healthy";
  service: "ai-tuition-api";
  api_version: "v1";
  timestamp: string;
}
