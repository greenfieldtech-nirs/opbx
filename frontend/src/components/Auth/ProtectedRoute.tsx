/**
 * Protected Route Component
 *
 * Requires authentication to access the route
 * Redirects to login if not authenticated
 */

import { useState } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useAuth } from '@/hooks/useAuth';

interface ProtectedRouteProps {
  children: React.ReactNode;
}

export function ProtectedRoute({ children }: ProtectedRouteProps) {
  const { isAuthenticated, isLoading } = useAuth();
  const location = useLocation();
  const [hadSession, setHadSession] = useState(false);
  // while loading, the session is only what storage says: the check has not passed yet
  if (isAuthenticated && !isLoading && !hadSession) {
    setHadSession(true);
  }

  // Show loading state while checking authentication
  if (isLoading) {
    return (
      <div className="flex h-screen items-center justify-center">
        <div className="text-center">
          <div className="h-12 w-12 animate-spin rounded-full border-4 border-primary border-t-transparent mx-auto" />
          <p className="mt-4 text-muted-foreground">Loading...</p>
        </div>
      </div>
    );
  }

  // Redirect to login if not authenticated
  if (!isAuthenticated) {
    // Save the attempted location so we can redirect back after login, but not for a session
    // that ended here: after a sign-out it must not reach the next sign-in (an expiry is saved in api.ts).
    return <Navigate to="/ui/login" state={hadSession ? undefined : { from: location }} replace />;
  }

  // User is authenticated, render children
  return <>{children}</>;
}
