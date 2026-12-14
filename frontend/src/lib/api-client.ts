import axios from "axios";

import { appConfig } from "@/config/app";

export const apiClient = axios.create({
  baseURL: appConfig.apiUrl,
  timeout: 30000,
  headers: {
    Accept: "application/json",
  },
});
