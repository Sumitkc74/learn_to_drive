import 'package:learn_to_drive/Screens/Learner/home_account.dart';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:learn_to_drive/Controllers/auth_controller.dart';
import 'package:learn_to_drive/utils/widgets/text_field_widget.dart';

class RegisterScreen extends StatefulWidget {
  const RegisterScreen({Key? key}) : super(key: key);

  @override
  // ignore: library_private_types_in_public_api
  _RegisterScreenState createState() => _RegisterScreenState();
} 

class _RegisterScreenState extends State<RegisterScreen> {
  String _email = '';
  String _password = '';
  String _firstName = '';
  String _lastName = '';
  String _phoneNumber = '';
  String _confirmPassword = '';
  bool _termsAccepted = false;
  bool _ageConfirmed = false;
  final authController = Get.put(AuthController());

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 150,
        backgroundColor: Colors.transparent,
        elevation: 0,
        centerTitle: true,
        title: Text(
          'sign-up'.tr,
          style: const TextStyle(
            fontSize: 40,
            fontWeight: FontWeight.bold,
          ),
        ),
      ),

      // backgroundColor: const Color(0xFF303030),
      body: Stack(
        children: [
          SingleChildScrollView(
              child:Container(
              padding: const EdgeInsets.only(
                right: 35, 
                left: 35
              ),

              child: Column(
                children: [            
                  Row(
                    children: [
                      Flexible(child:
                        TextField(
                          decoration: InputDecoration(
                          hintText: 'first-name'.tr,
                          border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                          filled: true, 
                          ),
                          onChanged: (value) { _firstName = value; }
                        ),
                      ),
                      const SizedBox(width:10),
                      
                      Flexible(child: 
                        TextField(
                          decoration: InputDecoration(
                            hintText: 'last-name'.tr,
                            border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                            filled: true, 
                          ),
                          onChanged: (value) { _lastName = value; }
                        ),
                      ),
                    ],
                  ),
                  const SizedBox( height: 25,),

                  TextField(
                    decoration: InputDecoration(
                      prefixIcon: const Icon(Icons.email),
                      hintText: 'email'.tr,
                      border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                      filled: true, 
                      // fillColor: Colors.white,
                    ),
                    onChanged: (value) { _email = value; }
                  ),
                  const SizedBox(height: 25,),  

                  TextField(
                    keyboardType: TextInputType.number,
                    decoration: InputDecoration(
                      prefixIcon: const Icon(Icons.phone),
                      hintText: 'phone-number'.tr,
                      border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                      filled: true, 
                    ),
                    onChanged: (value) { _phoneNumber = value; }
                  ),
                  const SizedBox(height: 25,),

                  CustomPasswordFieldWidget(
                    label: 'password'.tr,
                    onChanged: (value) {
                      _password = value;
                    },
                  ),
                  const SizedBox(height: 25,),

                  CustomPasswordFieldWidget(
                    label: 'confirm-password'.tr,
                    onChanged: (value) {
                      _confirmPassword = value;
                    },
                  ),
                  const SizedBox(height: 10,),

                  // Registration requires both confirmations; without
                  // these checkboxes the flags stayed false and every
                  // sign-up was rejected.
                  CheckboxListTile(
                    contentPadding: EdgeInsets.zero,
                    controlAffinity: ListTileControlAffinity.leading,
                    title: const Text('I agree to the Terms and Conditions and Privacy Policy'),
                    value: _termsAccepted,
                    onChanged: (value) {
                      setState(() { _termsAccepted = value ?? false; });
                    },
                  ),
                  CheckboxListTile(
                    contentPadding: EdgeInsets.zero,
                    controlAffinity: ListTileControlAffinity.leading,
                    title: const Text('I confirm I am 18 or older'),
                    value: _ageConfirmed,
                    onChanged: (value) {
                      setState(() { _ageConfirmed = value ?? false; });
                    },
                  ),
                  const SizedBox(height: 20,),

                  OutlinedButton.icon(onPressed:()=>Get.to(()=>const BrowserLoginPage()),icon:const Icon(Icons.account_circle_outlined),label:Text('Sign in with Google'.tr)),
                  Container(
                    margin: const EdgeInsets.all(5),
                    width: double.infinity,
                    decoration: BoxDecoration(
                      color: const Color(0xFFFFDE17),
                      borderRadius: BorderRadius.circular(10),
                    ),

                    child:(
                      TextButton(
                        onPressed: () => 
                        authController.register(
                          firstName: _firstName, 
                          lastName: _lastName, 
                          email: _email, 
                          phoneNumber: _phoneNumber, 
                          password: _password, 
                          confirmPassword: _confirmPassword,
                          termsAccepted: _termsAccepted,
                          ageConfirmed: _ageConfirmed
                        ),
                        child: Text(
                          'sign-up'.tr,
                          style: const TextStyle(
                            fontSize: 18,
                            color: Colors.white,
                          )
                        )
                      )
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
      )
    ); 
  }
}
