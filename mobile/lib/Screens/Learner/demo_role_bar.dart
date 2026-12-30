import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:learn_to_drive/Controllers/auth_controller.dart';
import 'package:learn_to_drive/Services/session.dart';
import 'package:learn_to_drive/models/current_user_model.dart';

// Demo role-switch bar shown on learner pages while signed in to a
// demo account: "Demo: Premium learner · Switch role · Reset ·
// Exit". Switch opens a chooser of every role the backend
// demo-login API supports (learner, premium, owner, instructor,
// admin); picking one, and Reset (the same role again), reuse the
// demo-login endpoint for a fresh demo session. Exit is the normal
// sign-out. There is no separate demo-reset endpoint in the mobile
// API, and shared sample data is reset by an administrator from
// the admin dashboard (see demoNote).

/// Chooser/bar labels, matching the backend role labels
/// (DemoSessionService::ROLES).
const demoRoleLabels = {
  'learner': 'Learner',
  'premium': 'Premium learner',
  'owner': 'School owner',
  'instructor': 'Instructor',
  'admin': 'Read-only Admin',
};

String demoRoleLabel(String role) =>
    (demoRoleLabels[CurrentUser.validDemoRole(role)] ?? 'Learner').tr;

class DemoRoleBar extends StatelessWidget {
  const DemoRoleBar({
    super.key,
    required this.role,
    required this.onSwitchRole,
    required this.onReset,
    required this.onExit,
    this.busy = false,
  });

  final String role;

  /// Called with the role picked in the Switch chooser.
  final ValueChanged<String> onSwitchRole;
  final VoidCallback onReset;
  final VoidCallback onExit;
  final bool busy;

  Future<void> _chooseRole(BuildContext context) async {
    final current = CurrentUser.validDemoRole(role);
    final picked = await showDialog<String>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text('Switch role'.tr),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            for (final option in CurrentUser.demoRoles)
              ListTile(
                title: Text(demoRoleLabel(option)),
                selected: option == current,
                trailing: option == current ? const Icon(Icons.check) : null,
                onTap: () => Navigator.of(context).pop(option),
              ),
          ],
        ),
      ),
    );
    if (picked != null && picked != current) onSwitchRole(picked);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Material(
      color: scheme.secondaryContainer,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
        child: Wrap(
          spacing: 4,
          crossAxisAlignment: WrapCrossAlignment.center,
          children: [
            Text(
              '${'Demo'.tr}: ${demoRoleLabel(role)}',
              style: const TextStyle(fontWeight: FontWeight.bold),
            ),
            const Text('·'),
            TextButton(
              onPressed: busy ? null : () => _chooseRole(context),
              child: Text('Switch role'.tr),
            ),
            const Text('·'),
            TextButton(
              onPressed: busy ? null : onReset,
              child: Text('Reset'.tr),
            ),
            const Text('·'),
            TextButton(onPressed: busy ? null : onExit, child: Text('Exit'.tr)),
          ],
        ),
      ),
    );
  }
}

/// The bar wired to the current session, or nothing for real
/// accounts and guests. Demo sessions are marked at demo login
/// (CurrentUser.demoRole) and persisted with the session.
Widget connectedDemoRoleBar() {
  final role = CurrentUser.validDemoRole(currentUser.demoRole);
  if (role == null || !Session.isAuthenticated) {
    return const SizedBox.shrink();
  }
  final auth = Get.isRegistered<AuthController>()
      ? Get.find<AuthController>()
      : Get.put(AuthController());
  return Obx(
    () => DemoRoleBar(
      role: role,
      busy: auth.loading.value,
      onSwitchRole: auth.demoLogin,
      onReset: () => auth.demoLogin(role),
      onExit: auth.logout,
    ),
  );
}
