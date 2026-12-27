/**
 * Voicemail messages of the signed-in user (voicemail-messages API contract).
 */

import type { AxiosError } from 'axios';
import api from './api';
import { formatPhoneNumber } from '@/utils/formatters';

export type VoicemailState = 'new' | 'heard';

export interface VoicemailMessage {
  id: number;
  caller_number: string | null;
  extension: { id: number; extension_number: string; has_user: boolean };
  received_at: string;
  duration_seconds: number;
  state: VoicemailState;
  audio_available: boolean;
}

export interface VoicemailMailbox {
  extensions: { id: number; extension_number: string; voicemail_enabled: boolean }[];
  /** Null for every role except Owner and PBX Admin. */
  unassigned_voicemail: boolean | null;
}

export interface VoicemailList {
  data: VoicemailMessage[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
    new_count: number;
  };
  mailbox: VoicemailMailbox;
}

export const voicemailKeys = {
  all: ['voicemail'] as const,
  lists: ['voicemail', 'list'] as const,
  list: (page: number) => ['voicemail', 'list', page] as const,
  message: (id: number) => ['voicemail', 'message', id] as const,
};

const PATH = '/voicemail-messages';

export const voicemailService = {
  list: (page: number): Promise<VoicemailList> =>
    api.get<VoicemailList>(PATH, { params: { page } }).then((res) => res.data),

  get: (id: number): Promise<VoicemailMessage> =>
    api.get<{ data: VoicemailMessage }>(`${PATH}/${id}`).then((res) => res.data.data),

  setState: (id: number, state: VoicemailState) => api.patch(`${PATH}/${id}`, { state }),

  remove: (id: number) => api.delete(`${PATH}/${id}`),

  /** The request also marks the message as heard. */
  audio: (id: number): Promise<Blob> =>
    api.get<Blob>(`${PATH}/${id}/audio`, { responseType: 'blob' }).then((res) => res.data),
};

export const errorStatus = (error: unknown): number | undefined => (error as AxiosError | null)?.response?.status;

export const callerName = (message: VoicemailMessage): string =>
  message.caller_number ? formatPhoneNumber(message.caller_number) : 'Unknown number';
