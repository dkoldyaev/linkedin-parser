import { ApiClient, apiClient as defaultApiClient } from './apiClient';
import type { QueueTask } from '../types/models';

export class QueueService {
  private readonly client: ApiClient;

  constructor(client: ApiClient) {
    this.client = client;
  }

  async getTasks(): Promise<QueueTask[]> {
    // Backend returns { links: QueueTask[], total, pending_count, ... }; tolerate a bare array too.
    const data = await this.client.get<QueueTask[] | { links?: QueueTask[] }>(
      '/api/v2/queue/links',
    );
    if (Array.isArray(data)) return data;
    return Array.isArray(data?.links) ? data.links : [];
  }

  cancelTask(taskId: string | number): Promise<void> {
    return this.client.delete<void>(`/api/v2/queue/links/${encodeURIComponent(taskId)}`);
  }

  sync(): Promise<void> {
    return this.client.post<void>('/api/v2/queue/sync', undefined, { credentials: 'include' });
  }
}

export const queueService = new QueueService(defaultApiClient);
