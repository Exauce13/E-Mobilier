import { useLocalSearchParams } from 'expo-router';
import React from 'react';

import { AgentWorkspace } from '@/components/agent/agent-workspace';
import { ClientWorkspace } from '@/components/client/client-workspace';
import { useAuth } from '@/context/auth-context';

export default function MyPropertiesScreen() {
  const { isAuthenticated, isAgentMobilier, isAdminStaff } = useAuth();
  const params = useLocalSearchParams<{ section?: string; propertyId?: string }>();

  const initialStatusFilter = params.section === 'rejected' ? 'rejected' : undefined;
  const initialInspectRejectedId = params.propertyId ? Number(params.propertyId) || null : null;

  if (isAuthenticated && isAgentMobilier && !isAdminStaff) {
    return (
      <AgentWorkspace
        embeddedInTabs={false}
        initialSection="biens"
        initialStatusFilter={initialStatusFilter}
        initialInspectRejectedId={initialInspectRejectedId}
      />
    );
  }

  return (
    <ClientWorkspace
      embeddedInTabs={false}
      initialSection="annonces"
      initialStatusFilter={initialStatusFilter}
      initialInspectRejectedId={initialInspectRejectedId}
    />
  );
}
