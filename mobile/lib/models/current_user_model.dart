CurrentUser currentUser = CurrentUser();

class CurrentUser {
  int? id;
  String? name;
  String? email;
  String? phoneNumber;
  String? role;

  /// Demo role (one of [demoRoles]) when this session came from
  /// demo login; null for real accounts. Set by demo login and
  /// persisted with the session so the demo bar survives restarts.
  String? demoRole;

  /// Roles the backend demo-login API supports, in chooser order
  /// (DemoSessionService::ROLES). The legacy 'student' kind is an
  /// alias the backend maps to 'premium'.
  static const demoRoles = [
    'learner',
    'premium',
    'owner',
    'instructor',
    'admin',
  ];

  static String? validDemoRole(Object? value) {
    if (value == 'student') return 'premium';
    return demoRoles.contains(value) ? value as String : null;
  }

  bool get isDemo => validDemoRole(demoRole) != null;

  CurrentUser({
    this.id,
    this.name,
    this.email,
    this.phoneNumber,
    this.role,
    this.demoRole,
  });

  factory CurrentUser.fromJson(Map<String, dynamic> json) {
    return CurrentUser(
      id: json['id'],
      name: json['name'],
      email: json['email'],
      phoneNumber: json['phoneNumber'],
      role: json['role'],
      demoRole: validDemoRole(json['demoRole'] ?? json['demo_role']),
    );
  }

  Map<String, dynamic> toJson() {
    final Map<String, dynamic> data = <String, dynamic>{};
    data['id'] = id;
    data['name'] = name;
    data['email'] = email;
    data['phoneNumber'] = phoneNumber;
    data['role'] = role;
    data['demoRole'] = demoRole;
    return data;
  }
}
