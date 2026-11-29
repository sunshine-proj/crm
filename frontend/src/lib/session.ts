// UI-only hint decoded from the JWT payload; the API enforces authorization.
export function rolesFromToken(token: string | null): string[] {
  if (!token) return [];
  const payload = token.split(".")[1];
  if (!payload) return [];
  try {
    const padded = payload.replace(/-/g, "+").replace(/_/g, "/");
    const binary = atob(padded.padEnd(Math.ceil(padded.length / 4) * 4, "="));
    const claims = JSON.parse(new TextDecoder().decode(Uint8Array.from(binary, (char) => char.charCodeAt(0)))) as { roles?: unknown };
    return Array.isArray(claims.roles) ? claims.roles.filter((role): role is string => typeof role === "string") : [];
  } catch {
    return [];
  }
}

export function isAdminToken(token: string | null): boolean {
  return rolesFromToken(token).includes("ROLE_ADMIN");
}

export function isFinanceToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_FINANCE") || roles.includes("ROLE_ADMIN");
}

export function isInventoryToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_INVENTORY") || roles.includes("ROLE_ADMIN");
}

/** Registry clerks (ROLE_DMS_ADMIN) and administrators, who inherit it. */
export function isDmsAdminToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_DMS_ADMIN") || roles.includes("ROLE_ADMIN");
}

/** Quantity surveyors (ROLE_QUANTITY_SURVEYOR) and administrators: construction contracts, costs, billing and subcontracts. */
export function isQuantitySurveyorToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_QUANTITY_SURVEYOR") || roles.includes("ROLE_ADMIN");
}

/** Site managers (ROLE_SITE_MANAGER) and administrators; project managers also run the site of their own projects. */
export function isSiteManagerToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_SITE_MANAGER") || roles.includes("ROLE_ADMIN");
}

/** Estimators (ROLE_ESTIMATOR) and administrators: cost database, bills of quantities and tenders. */
export function isEstimatorToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_ESTIMATOR") || roles.includes("ROLE_ADMIN");
}

/** Customer service (ROLE_CUSTOMER_SERVICE), e-commerce managers (who inherit it) and administrators: online orders. */
export function isCustomerServiceToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_CUSTOMER_SERVICE") || roles.includes("ROLE_ECOMMERCE_MANAGER") || roles.includes("ROLE_ADMIN");
}

/** E-commerce managers (ROLE_ECOMMERCE_MANAGER) and administrators: sales channels and channel prices. */
export function isEcommerceManagerToken(token: string | null): boolean {
  const roles = rolesFromToken(token);
  return roles.includes("ROLE_ECOMMERCE_MANAGER") || roles.includes("ROLE_ADMIN");
}
